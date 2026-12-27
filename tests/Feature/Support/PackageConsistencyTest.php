<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Kraite\Core\CoreServiceProvider;
use Kraite\Core\Jobs\Lifecycles\Position\Bybit\DispatchPositionJob as BybitDispatchPositionJob;
use Kraite\Core\Jobs\Lifecycles\Position\Kucoin\DispatchPositionJob as KucoinDispatchPositionJob;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ApiSystem;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\Position;
use Kraite\Core\Support\ApiClients\REST\BinanceApiClient;
use Kraite\Core\Support\Backtest\BinanceRestCandleFetcher;
use Kraite\Core\Support\Throttlers\BinanceThrottler;
use StepDispatcher\Models\Step;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    Http::preventStrayRequests();
    Cache::put(Kraite::IP_CACHE_KEY, '127.0.0.1', 600);
});

// The step tables belong to the step-dispatcher package.
it('has no index that repeats another one', function (): void {
    $tables = [];
    foreach (DB::select('SELECT table_name AS t, index_name AS i, MIN(non_unique) AS nu, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS c FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name NOT LIKE \'%steps%\' GROUP BY table_name, index_name') as $index) {
        $tables[$index->t][] = $index;
    }

    $repeated = [];
    foreach ($tables as $table => $indexes) {
        foreach ($indexes as $a) {
            foreach ($indexes as $b) {
                $same = $a->c === $b->c && ((int) $b->nu === 0 || $a->i > $b->i);
                if ($a->i !== $b->i && (int) $a->nu === 1 && ($same || $b->c === $a->c.',id')) {
                    $repeated[] = "{$table}.{$a->i} ({$a->c}) repeats {$b->i} ({$b->c})";
                }
            }
        }
    }

    expect($repeated)->toBe([]);
});

it('opens a position with the same steps on', function (string $exchange, string $class): void {
    $system = ApiSystem::factory()->exchange()->create(['canonical' => $exchange]);
    $coin = ExchangeSymbol::factory()->create(['api_system_id' => $system->id, 'token' => 'OPEN', 'quote' => 'USDT']);
    $account = Account::factory()->create(['api_system_id' => $system->id]);
    $position = Position::factory()->long()->create(['account_id' => $account->id, 'exchange_symbol_id' => $coin->id, 'status' => 'new', 'total_limit_orders' => 4]);
    $job = new $class($position->id);
    $job->step = Step::create([
        'class' => $class,
        'queue' => 'positions',
        'relatable_type' => Position::class,
        'relatable_id' => $position->id,
        'arguments' => ['positionId' => $position->id],
        'block_uuid' => (string) Str::uuid(),
        'index' => 1,
    ]);

    $first = $job->compute();
    $second = $job->compute();
    $steps = Step::query()->where('block_uuid', $job->step->fresh()->child_block_uuid)->orderBy('id')->get();

    expect($first)->toBe(['position_id' => $position->id, 'message' => 'Position dispatching initiated'])
        ->and($second['message'])->toBe('Retry detected — child block already populated, no-op.')
        ->and($steps->map(fn (Step $step): string => implode(' ', [$step->index, $step->type, $step->queue, Str::after($step->class, 'Kraite\\Core\\Jobs\\')]))->all())->toBe([
            '1 default positions Atomic\\Position\\VerifyTradingPairNotOpenJob',
            '2 default positions Atomic\\Position\\SetMarginModeJob',
            '3 default positions Atomic\\Position\\PreparePositionDataJob',
            '4 default positions Atomic\\Position\\DetermineLeverageJob',
            '5 default positions Atomic\\Position\\SetLeverageJob',
            '6 default positions Atomic\\Position\\VerifyOrderNotionalForMarketOrderJob',
            '7 default positions Atomic\\Order\\PlaceMarketOrderJob',
            '8 default positions Atomic\\Order\\DispatchLimitOrdersJob',
            '9 default positions Atomic\\Order\\PlaceStopLossOrderJob',
            '10 default positions Atomic\\Order\\PlaceProfitOrderJob',
            '11 default positions Atomic\\Position\\ActivatePositionJob',
            '1 resolve-exception positions Lifecycles\\Position\\CancelPositionJob',
        ])
        ->and($steps->last()->arguments)->toBe(['positionId' => $position->id, 'message' => 'Position opening failed during dispatch workflow']);
})->with([
    'KuCoin' => ['kucoin', KucoinDispatchPositionJob::class],
    'Bybit' => ['bybit', BybitDispatchPositionJob::class],
]);

it('reads the stored mail key when mail is first used', function (): void {
    Kraite::query()->updateOrCreate(['id' => 1], ['email' => 'admin@example.test'])->forceFill(['resend_api_key' => 'stored-key'])->save();
    config(['services.resend.key' => 'environment-key']);
    app()->forgetInstance('mail.manager');

    app('mail.manager');

    expect(config('services.resend.key') === 'stored-key')->toBeTrue();
});

it('downloads backtest candles inside the shared Binance limit', function (): void {
    $binance = ApiSystem::query()->firstWhere('canonical', 'binance') ?? ApiSystem::factory()->exchange()->create(['canonical' => 'binance']);
    $coin = ExchangeSymbol::factory()->create(['api_system_id' => $binance->id, 'token' => 'SOL', 'quote' => 'USDT']);
    $time = intdiv(time(), 86400) * 86400 - 86400;
    Http::fake(['fapi.binance.com/*' => Http::response([[$time * 1000, '1', '2', '0.5', '1.5', '10']], 200, ['x-mbx-used-weight-1m' => '777'])]);

    expect((new BinanceRestCandleFetcher)->fetch($coin, '1d', $time)['inserted'])->toBe(1)
        ->and(Cache::get('binance:'.Kraite::ip().':weight:1m'))->toBe(777);
    Http::assertSentCount(1);

    BinanceThrottler::recordIpBan(60);
    expect(fn () => (new BinanceRestCandleFetcher)->fetch($coin, '1d', $time))->toThrow(Exception::class, 'this IP is banned');
    Http::assertSentCount(1);
});

it('asks exchanges for compressed answers', function (): void {
    $client = new BinanceApiClient(['url' => 'https://fapi.binance.com', 'api_key' => 'k', 'api_secret' => 's']);
    $http = (new ReflectionProperty($client, 'httpRequest'))->getValue($client);

    expect($http->getConfig('headers')['Accept-Encoding'])->toBe('gzip');
});

it('offers no Kraken connection and no setting without effect', function (): void {
    $config = require dirname((new ReflectionClass(CoreServiceProvider::class))->getFileName(), 2).'/config/kraite.php';
    $keys = array_keys(Arr::dot($config));

    expect(array_values(array_filter($keys, fn (string $key): bool => preg_match('/kraken|bracket_headroom_pct|track_weight|track_orders_per_account|auto_fetch_limits|keep_alive_alert/', $key) === 1)))->toBe([]);
});
