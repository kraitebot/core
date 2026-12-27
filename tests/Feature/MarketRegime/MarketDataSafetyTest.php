<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Kraite\Core\Enums\ProjectionFormat;
use Kraite\Core\Enums\ProjectionScenario;
use Kraite\Core\Indicators\RefreshData\BollingerBandsIndicator;
use Kraite\Core\Jobs\Models\ExchangeSymbol\CalculateBtcCorrelationJob;
use Kraite\Core\Jobs\Models\ExchangeSymbol\CalculateBtcElasticityJob;
use Kraite\Core\Jobs\Models\ExchangeSymbol\DispatchPerSymbolKlineBlocksJob;
use Kraite\Core\Jobs\Models\ExchangeSymbol\FetchKlinesJob;
use Kraite\Core\Jobs\Models\MarketRegime\ComputeMarketRegimeJob;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ApiSystem;
use Kraite\Core\Models\Candle;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\Position;
use Kraite\Core\Models\Symbol;
use Kraite\Core\Observers\ExchangeSymbolObserver;
use Kraite\Core\Support\ApiDataMappers\Kucoin\KucoinApiDataMapper;
use Kraite\Core\Support\Backtest\CandleCoverageVerifier;
use Kraite\Core\Support\Financial\ProjectionCompounder;
use Kraite\Core\Support\Financial\ReportingDay;
use Kraite\Core\Support\Financial\Window;
use Kraite\Core\Support\MarketRegime\BscsPositionPolicy;
use Kraite\Core\Support\MarketRegime\BscsState;
use StepDispatcher\Models\Step;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    Http::preventStrayRequests();
    ExchangeSymbolObserver::resetBinanceSystemIdCache();
    $this->binance = ApiSystem::query()->firstWhere('canonical', 'binance') ?? ApiSystem::factory()->exchange()->create(['canonical' => 'binance', 'is_active' => true]);
    $this->binance->update(['is_active' => true]);
    Kraite::query()->updateOrCreate(['id' => 1], ['timeframes' => ['1h']]);
    $this->coin = fn (string $token, string $quote = 'USDT', array $attributes = []): ExchangeSymbol => ExchangeSymbol::factory()->create([
        'api_system_id' => $this->binance->id,
        'symbol_id' => (Symbol::query()->firstWhere('token', $token) ?? Symbol::factory()->create(['token' => $token]))->id,
        'token' => $token,
        'quote' => $quote,
        ...$attributes,
    ]);
    $this->candle = fn (ExchangeSymbol $coin, int $time, string $close, array $attributes = []) => Candle::query()->insert([
        'exchange_symbol_id' => $coin->id, 'timeframe' => '1h', 'timestamp' => $time,
        'candle_time_utc' => gmdate('Y-m-d H:i:s', $time), 'candle_time_local' => gmdate('Y-m-d H:i:s', $time),
        'open' => $close, 'high' => $close, 'low' => $close, 'close' => $close, 'volume' => '1',
        'created_at' => now(), 'updated_at' => now(), ...$attributes,
    ]);
});

it('measures how far a coin follows Bitcoin on the newest candles', function (): void {
    [$btc, $coin] = [($this->coin)('BTC'), ($this->coin)('SOL')];
    $start = 1_780_000_000 - (1_780_000_000 % 3600);
    // Older part: the coin moves 5 times as far. Newest three candles: twice.
    foreach ([['100', '100'], ['101', '105'], ['102', '110.2'], ['100', '100'], ['110', '120'], ['121', '144']] as $i => [$btcClose, $coinClose]) {
        ($this->candle)($btc, $start + $i * 3600, $btcClose);
        ($this->candle)($coin, $start + $i * 3600, $coinClose);
    }

    $result = (new CalculateBtcElasticityJob($coin->id))->calculateElasticityForTimeframe($coin, $btc, '1h', ['window_size' => 3, 'min_movement_threshold' => 0.001]);

    expect(round($result['elasticity_long'], 6))->toBe(2.0)
        ->and($result['movements_analyzed_long'])->toBe(2);
});

it('gives equal prices the same rank', function (array $prices, array $ranks): void {
    expect((new CalculateBtcCorrelationJob(1))->rankArray($prices))->toEqual($ranks);
})->with([
    [[5, 5, 7], [1.5, 1.5, 3]],
    [[7, 5, 5, 5, 1], [5, 3, 3, 3, 1]],
    [[3, 1, 2], [3, 1, 2]],
    [[], []],
]);

it('does not call a market score fresh when its prices are old', function (int $hoursOld, bool $fresh): void {
    $btc = ($this->coin)('BTC');
    $newest = CarbonImmutable::now()->startOfHour()->subHours($hoursOld);
    foreach (range(0, 359) as $i) {
        ($this->candle)($btc, $newest->subHours($i)->getTimestamp(), '100');
    }

    expect((new ComputeMarketRegimeJob)->compute()['computed'])->toBeTrue()
        ->and(BscsState::current()->syncedAt()->getTimestamp())->toBe($fresh ? now()->startOfHour()->getTimestamp() : $newest->addHour()->getTimestamp())
        ->and(BscsState::current()->isStale())->toBe(! $fresh);
})->with([[0, true], [1, true], [12, false]]);

it('keeps showing a running market pause after the hourly calculation', function (?int $hoursLeft, bool $shown): void {
    Kraite::query()->find(1)->forceFill(['bscs_block_active' => true, 'bscs_cooldown_until' => $hoursLeft === null ? null : now()->addHours($hoursLeft)])->save();
    $btc = ($this->coin)('BTC');
    foreach (range(0, 359) as $i) {
        ($this->candle)($btc, now()->startOfHour()->subHours($i)->getTimestamp(), '100');
    }

    (new ComputeMarketRegimeJob)->compute();

    expect(Kraite::query()->find(1)->bscs_block_active)->toBe($shown);
})->with([[5, true], [-1, false], [null, false]]);

it('does not stop openings on a market score that is hours out of date', function (int $score, int $hours, int $slots): void {
    Kraite::query()->find(1)->forceFill(['bscs_score' => $score, 'bscs_synced_at' => now()->subHours($hours), 'bscs_cooldown_until' => null])->save();
    $account = Account::factory()->create(['total_positions_long' => 6, 'total_positions_short' => 6]);

    $caps = (new BscsPositionPolicy($account, BscsState::current()))->max();

    expect([$caps->effectiveLongs(), $caps->effectiveShorts()])->toBe([$slots, $slots]);
})->with([[85, 0, 0], [85, 3, 0], [85, 7, 6], [65, 0, 3], [65, 7, 6]]);

it('reports old price data as old', function (int $hours, bool $fresh): void {
    $coin = ($this->coin)('SOL');
    ($this->candle)($coin, now()->subHours($hours)->getTimestamp(), '1');

    $report = (new CandleCoverageVerifier)->verify($coin, '1h');

    expect($report['staleness_hours'])->toEqual($hours)->and($report['is_fresh'])->toBe($fresh);
})->with([[240, false], [1, true]]);

it('refreshes Bitcoin candles when only a Bitcoin position is open', function (): void {
    $btc = ($this->coin)('BTC');
    Position::factory()->long()->create(['exchange_symbol_id' => $btc->id, 'status' => 'active']);
    Step::query()->delete();

    $this->artisan('kraite:cron-fetch-klines --only-active-positions --timeframe=1h')->assertSuccessful();

    expect(Step::query()->where('class', FetchKlinesJob::class)->get()->pluck('arguments.exchangeSymbolId')->all())->toBe([$btc->id])
        ->and(Step::query()->where('class', DispatchPerSymbolKlineBlocksJob::class)->count())->toBe(0);
});

it('shows the answer of the coin eligibility check', function (): void {
    $this->artisan('kraite:ingestion-is-eligible NOPE')->expectsOutputToContain('No results found on CoinMarketCap for token: NOPE')->assertFailed();
});

it('keeps a coin listed while one Binance pair remains', function (): void {
    $usdt = ($this->coin)('SOL');
    $usdc = ($this->coin)('SOL', 'USDC');
    $other = ApiSystem::query()->firstWhere('canonical', 'bybit') ?? ApiSystem::factory()->exchange()->create(['canonical' => 'bybit']);
    $sibling = ($this->coin)('SOL', 'USDT', ['api_system_id' => $other->id]);
    $listed = fn (): bool => (bool) DB::table('exchange_symbols')->where('id', $sibling->id)->value('overlaps_with_binance');
    expect($listed())->toBeTrue();

    $usdc->fresh()->update(['is_marked_for_delisting' => true]);
    expect($listed())->toBeTrue();

    $usdt->fresh()->update(['is_marked_for_delisting' => true]);
    expect($listed())->toBeFalse();
    $sibling->fresh()->update(['min_notional' => 7]);
    expect($listed())->toBeFalse();

    $usdt->fresh()->update(['is_marked_for_delisting' => false]);
    expect($listed())->toBeTrue();
});

it('reads the Bollinger signal from the price', function (string $close, ?string $direction): void {
    $coin = ($this->coin)('SOL');
    ($this->candle)($coin, 1_780_002_000, $close);
    $indicator = new BollingerBandsIndicator($coin, ['interval' => '1h']);
    $indicator->load(['valueUpperBand' => [110, 110], 'valueMiddleBand' => [100, 100], 'valueLowerBand' => [90, 90], 'timestamp' => [1_779_998_400, 1_780_002_000]]);

    expect($indicator->direction())->toBe($direction);
})->with([['91', 'LONG'], ['109', 'SHORT'], ['100', null]]);

it('gives no Bollinger signal without the price of that candle', function (): void {
    $coin = ($this->coin)('SOL');
    ($this->candle)($coin, 1_779_998_400, '91');
    $indicator = new BollingerBandsIndicator($coin, ['interval' => '1h']);
    $bands = ['valueUpperBand' => [110, 110], 'valueMiddleBand' => [100, 100], 'valueLowerBand' => [90, 90]];

    $indicator->load([...$bands, 'timestamp' => [1_779_998_400, 1_780_002_000]]);
    expect($indicator->direction())->toBeNull();
    $indicator->load($bands);
    expect($indicator->direction())->toBeNull();
});

it('projects the same number of days for every reporting day', function (int $offset, string $now, int $days): void {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $wallet = '1000';
    foreach (range(1, $days) as $ignored) {
        $wallet = bcmul($wallet, '1.01', 8);
    }

    expect(ProjectionCompounder::compute(
        scenarios: ['pessimistic_pct' => '0', 'neutral_pct' => '0.01', 'optimistic_pct' => '0', 'days_observed' => 1],
        currentWallet: '1000',
        realizedPct: 0.0,
        realizedAmount: '0',
        scenario: ProjectionScenario::Neutral,
        window: Window::thisMonth(CarbonImmutable::now('UTC'), new ReportingDay($offset)),
        format: ProjectionFormat::Amount,
    ))->toBe(bcsub($wallet, '1000', 8));
})->with([
    [0, '2026-07-16 12:00:00', 15],
    [120, '2026-07-16 12:00:00', 15],
    [-300, '2026-07-16 12:00:00', 15],
    [-300, '2026-07-17 03:00:00', 15],
    [120, '2026-07-16 23:00:00', 14],
    [840, '2026-07-16 09:00:00', 15],
]);

it('writes very small KuCoin price steps as plain numbers', function (string $step, int $precision, string $text): void {
    $body = '{"code":"200000","data":[{"symbol":"XUSDTM","isInverse":false,"status":"Open","baseCurrency":"X","quoteCurrency":"USDT","lotSize":1,"multiplier":'.$step.',"tickSize":'.$step.'}]}';

    $row = array_values((new KucoinApiDataMapper)->resolveQueryMarketDataResponse(new Response(200, [], $body)))[0];

    expect($row['pricePrecision'])->toBe($precision)
        ->and($row['tickSize'])->toBe($text)
        ->and($row['kucoinMultiplier'])->toBe($text);
})->with([['0.0000001', 7, '0.0000001'], ['0.00001', 5, '0.00001'], ['0.00025', 5, '0.00025'], ['1', 0, '1'], ['0.1', 1, '0.1']]);
