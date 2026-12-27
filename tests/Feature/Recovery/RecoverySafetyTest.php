<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Kraite\Core\Commands\Cronjobs\OptimizeBreadcrumbTablesCommand;
use Kraite\Core\Commands\RecoverPositionsCommand;
use Kraite\Core\Jobs\Lifecycles\Order\Bitget\PrepareOrderCorrectionJob as BitgetPrepareOrderCorrectionJob;
use Kraite\Core\Jobs\Lifecycles\Order\PrepareOrderCorrectionJob;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ApiSystem;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\Order;
use Kraite\Core\Models\Position;
use Kraite\Core\Models\Symbol;
use Kraite\Core\Support\ApiDataMappers\Binance\BinanceApiDataMapper;
use Kraite\Core\Support\ApiDataMappers\Bybit\BybitApiDataMapper;
use Kraite\Core\Support\ApiDataMappers\Kucoin\KucoinApiDataMapper;
use Kraite\Core\Support\Health\ExchangeErrorStorm;
use Kraite\Core\Support\Health\Remediation\TradingCooldown;
use Kraite\Core\Support\MaintenanceMode;
use Kraite\Core\Support\Recovery\RecovererResolver;
use Kraite\Core\Support\Recovery\RecoveryReport;
use StepDispatcher\Models\Step;
use StepDispatcher\States\Completed;
use StepDispatcher\States\Running;
use StepDispatcher\Support\Steps;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    config([
        'kraite.freeze.marker_path' => sys_get_temp_dir().'/kraite-freeze-'.uniqid(),
        'kraite.position_safety.flat_confirmation_delay_seconds' => 0,
        'kraite.notifications_enabled' => false,
    ]);
    Http::preventStrayRequests();
    Kraite::query()->updateOrCreate(['id' => 1], ['email' => 'admin@example.test', 'allow_opening_positions' => true]);
    $this->monitoringLock = acquireKraiteTestLock('shared-monitoring-directory');
    $this->monitoringFiles = File::exists(base_path('monitoring')) ? File::files(base_path('monitoring')) : null;
})->afterEach(function (): void {
    if ($this->monitoringFiles === null) {
        File::deleteDirectory(base_path('monitoring'));
    } else {
        $known = array_map(strval(...), $this->monitoringFiles);
        foreach (File::files(base_path('monitoring')) as $file) {
            if (! in_array((string) $file, $known, true)) {
                File::delete((string) $file);
            }
        }
    }
    releaseKraiteTestLock($this->monitoringLock);
});

function recoveryAccount(string $exchange = 'binance', array $tokens = ['APE'], array $attributes = []): Account
{
    $system = ApiSystem::factory()->exchange()->create(['canonical' => $exchange, 'name' => ucfirst($exchange), 'recvwindow_margin' => 5000]);

    foreach ($tokens as $token) {
        ExchangeSymbol::factory()->create([
            'api_system_id' => $system->id,
            'symbol_id' => Symbol::factory()->create(['token' => $token])->id,
            'token' => $token,
            'quote' => 'USDT',
            'asset' => $exchange === 'kucoin' ? $token.'USDTM' : $token.'USDT',
        ]);
    }

    return Account::factory()->create([
        'api_system_id' => $system->id,
        'is_active' => true,
        'trading_quote' => 'USDT',
        'on_hedge_mode' => true,
        'allow_other_positions' => false,
        'allow_other_orders' => false,
        $exchange.'_api_key' => 'key',
        $exchange.'_api_secret' => 'secret',
        ...($exchange === 'bitget' || $exchange === 'kucoin' ? [$exchange.'_passphrase' => 'phrase'] : []),
        ...$attributes,
    ]);
}

/**
 * @param  array<string, mixed>  $answers  part of the address => answer
 */
function fakeExchange(array $answers): void
{
    Http::fake(function (Request $request) use ($answers) {
        foreach ($answers as $path => $answer) {
            if (str_contains($request->url(), $path)) {
                $answer = $answer instanceof Closure ? $answer($request) : $answer;

                return is_array($answer) ? Http::response($answer) : $answer;
            }
        }

        return Http::response([]);
    });
}

function binancePosition(string $symbol, string $amount): array
{
    return ['symbol' => $symbol, 'positionAmt' => $amount, 'positionSide' => 'LONG', 'entryPrice' => '1.50', 'breakEvenPrice' => '1.50', 'leverage' => '5', 'updateTime' => now()->getTimestampMs()];
}

function binanceBalance(): array
{
    return [
        '/balance' => [['asset' => 'USDT', 'balance' => '1000', 'crossWalletBalance' => '1000', 'availableBalance' => '500']],
        '/account' => ['totalWalletBalance' => '1000', 'availableBalance' => '500', 'totalUnrealizedProfit' => '0', 'totalMaintMargin' => '0', 'totalMarginBalance' => '1000', 'assets' => []],
    ];
}

function recoverInline(Account $account, array $options = []): int
{
    return Artisan::call('kraite:recover-positions', ['--account_id' => $account->id, '--inline' => true, ...$options]);
}

it('keeps openings off when the rebuild of an account breaks', function (): void {
    $account = recoveryAccount();
    fakeExchange([...binanceBalance(), 'positionRisk' => fn () => Http::response(['code' => -1121, 'msg' => 'Invalid symbol.'], 400)]);

    $result = recoverInline($account);

    expect($result)->toBe(1)
        ->and(Kraite::query()->find(1)->allow_opening_positions)->toBeFalse();
});

it('keeps openings off when one position cannot be rebuilt', function (): void {
    $account = recoveryAccount();
    Position::creating(fn () => throw new RuntimeException('no room'));
    fakeExchange([...binanceBalance(), 'positionRisk' => [binancePosition('APEUSDT', '10')]]);

    try {
        $result = recoverInline($account);
    } finally {
        Position::flushEventListeners();
        Position::clearBootedModels();
    }

    expect($result)->toBe(1)
        ->and(Kraite::query()->find(1)->allow_opening_positions)->toBeFalse();
});

it('counts an account whose rebuild broke on another server as failed', function (?array $payload, int $failures): void {
    $workflow = (string) Str::uuid();
    Steps::usingPrefix('trading', function () use ($workflow, $payload): void {
        $step = Step::create(['class' => 'Job', 'queue' => 'positions', 'arguments' => [], 'workflow_id' => $workflow, 'index' => 1]);
        Step::query()->whereKey($step->id)->update(['state' => Completed::class, 'response' => json_encode($payload)]);
    });

    $counted = (new ReflectionMethod(RecoverPositionsCommand::class, 'aggregateFanOutResults'))
        ->invoke(new RecoverPositionsCommand, $workflow, new RecoveryReport);

    expect($counted)->toBe($failures);
})->with([
    'rebuild broke' => [['accounts_ok' => 0, 'accounts_skipped' => 1, 'accounts_failed' => 1], 1],
    'position broke' => [['accounts_ok' => 1, 'positions_failed' => 2], 1],
    'skipped on purpose' => [['accounts_ok' => 0, 'accounts_skipped' => 1], 0],
    'no result' => [null, 1],
]);

it('keeps openings off when the exchange does not answer for an account', function (Closure $balance): void {
    $account = recoveryAccount();
    fakeExchange(['/balance' => $balance, '/account' => $balance, 'positionRisk' => []]);

    expect(recoverInline($account))->toBe(1)
        ->and(Kraite::query()->find(1)->allow_opening_positions)->toBeFalse();
})->with([
    'refused' => [fn (): Closure => fn () => Http::response(['code' => -2015, 'msg' => 'Invalid API-key.'], 401)],
    'empty answer' => [fn (): Closure => fn (): array => []],
]);

it('does not rebuild a position from an incomplete order list', function (string $broken): void {
    $account = recoveryAccount();
    fakeExchange([
        ...binanceBalance(),
        $broken => fn () => Http::response(['code' => -1121, 'msg' => 'Invalid symbol.'], 400),
        'positionRisk' => [binancePosition('APEUSDT', '10')],
    ]);
    $report = new RecoveryReport;

    RecovererResolver::for($account, $report)->run();

    expect(Position::query()->count())->toBe(0)
        ->and(Order::query()->count())->toBe(0)
        ->and($report->positionsCreated)->toBe(0)
        ->and($report->positionsFailed)->toBe(1);
})->with(['open orders' => '/openOrders', 'stop orders' => '/openAlgoOrders', 'fills' => '/userTrades']);

it('does not record a live order as ended when the order list cannot be read', function (bool $readable, array $types): void {
    $account = recoveryAccount();
    Position::factory()->long()->create([
        'account_id' => $account->id,
        'exchange_symbol_id' => ExchangeSymbol::query()->where('api_system_id', $account->api_system_id)->value('id'),
        'parsed_trading_pair' => 'APEUSDT',
        'status' => 'active',
        'quantity' => '10',
    ]);
    $fill = ['symbol' => 'APEUSDT', 'positionSide' => 'LONG', 'price' => '1.5'];
    fakeExchange([
        '/openOrders' => fn () => $readable ? [] : Http::response(['code' => -1121, 'msg' => 'Invalid symbol.'], 400),
        '/userTrades' => [
            [...$fill, 'orderId' => 11, 'side' => 'BUY', 'qty' => '12', 'time' => now()->subHour()->getTimestampMs()],
            [...$fill, 'orderId' => 12, 'side' => 'SELL', 'qty' => '2', 'time' => now()->subMinutes(5)->getTimestampMs()],
        ],
        '/allOrders' => [['orderId' => 11, 'type' => 'MARKET'], ['orderId' => 12, 'type' => 'LIMIT']],
        'positionRisk' => [binancePosition('APEUSDT', '10')],
    ]);
    $report = new RecoveryReport;

    RecovererResolver::for($account, $report)->run();

    expect(Order::query()->orderBy('exchange_order_id')->pluck('type')->all())->toBe($types)
        ->and($report->positionsFailed)->toBe(0);
})->with([
    'list read' => [true, ['MARKET', 'PROFIT-LIMIT']],
    'list failed' => [false, ['MARKET']],
]);

it('does not let an old incident lift the halt of a running recovery', function (): void {
    $cooldown = app(TradingCooldown::class);
    $cooldown->enter('exchange_error_storm', []);
    Kraite::query()->find(1)->update(['allow_opening_positions' => true]);

    expect($cooldown->freezeForRecovery())->toBeTrue()
        ->and(app(ExchangeErrorStorm::class)->releaseWhenClean())->toBeFalse()
        ->and($cooldown->isActive())->toBeTrue();
});

it('keeps a trading halt that starts while recovery runs', function (): void {
    $account = recoveryAccount();
    fakeExchange([...binanceBalance(), 'positionRisk' => function (): array {
        app(TradingCooldown::class)->enter('position_structure_broken', ['position' => 1]);

        return [];
    }]);

    $result = recoverInline($account);

    expect($result)->toBe(0)
        ->and(Kraite::query()->find(1)->allow_opening_positions)->toBeFalse()
        ->and(app(TradingCooldown::class)->activeIncidentTrigger())->toBe('position_structure_broken');
});

it('turns openings on again after a clean recovery and after a preview', function (array $options): void {
    $account = recoveryAccount();
    fakeExchange([...binanceBalance(), 'positionRisk' => []]);

    expect(recoverInline($account, $options))->toBe(0)
        ->and(Kraite::query()->find(1)->allow_opening_positions)->toBeTrue()
        ->and(app(TradingCooldown::class)->enter('later', []))->toBeTrue()
        ->and(app(TradingCooldown::class)->enter('again', []))->toBeFalse();
})->with([[[]], [['--dry-run' => true]]]);

it('recovers a partly filled take-profit as one order', function (int $ladderOrders): void {
    $account = recoveryAccount();
    $now = now()->getTimestampMs();
    $entries = [['orderId' => 1, 'side' => 'BUY', 'qty' => '5', 'price' => '1.60', 'time' => $now - 5000, 'positionSide' => 'LONG']];
    $types = [['orderId' => 1, 'type' => 'MARKET'], ['orderId' => 9, 'type' => 'LIMIT']];
    if ($ladderOrders === 1) {
        $entries[] = ['orderId' => 2, 'side' => 'BUY', 'qty' => '5', 'price' => '1.40', 'time' => $now - 4000, 'positionSide' => 'LONG'];
        $types[] = ['orderId' => 2, 'type' => 'LIMIT'];
    }
    $held = (string) (5 * count($entries) - 2);
    fakeExchange([
        'positionRisk' => [binancePosition('APEUSDT', $held)],
        'openOrders' => [['orderId' => 9, 'clientOrderId' => (string) Str::uuid(), 'symbol' => 'APEUSDT', 'type' => 'LIMIT', 'side' => 'SELL', 'positionSide' => 'LONG', 'reduceOnly' => true, 'status' => 'PARTIALLY_FILLED', 'price' => '1.65', 'origQty' => (string) (5 * count($entries)), 'updateTime' => $now]],
        'userTrades' => fn (Request $request): array => str_contains($request->url(), 'startTime') ? [] : [...$entries, ['orderId' => 9, 'side' => 'SELL', 'qty' => '2', 'price' => '1.65', 'time' => $now - 1000, 'positionSide' => 'LONG']],
        'allOrders' => $types,
    ]);
    $report = new RecoveryReport;

    RecovererResolver::for($account, $report)->run();

    $orders = Position::query()->where('account_id', $account->id)->sole()->orders()->orderBy('exchange_order_id')->get();

    expect($report->warnings)->toBe([])
        ->and($orders->pluck('type', 'exchange_order_id')->all())
        ->toBe(['1' => 'MARKET', ...($ladderOrders === 1 ? ['2' => 'LIMIT'] : []), '9' => 'PROFIT-LIMIT'])
        ->and($orders->firstWhere('exchange_order_id', '9')->status)->toBe('PARTIALLY_FILLED')
        ->and((float) $orders->firstWhere('exchange_order_id', '9')->filled_quantity)->toBe(2.0)
        ->and((float) $orders->first()->position->executedQuantity(lessExits: true))->toBe((float) $held);
})->with([0, 1]);

it('does not take an ended partial exit for a finished exit', function (): void {
    $account = recoveryAccount();
    $now = now()->getTimestampMs();
    fakeExchange([
        'positionRisk' => [binancePosition('APEUSDT', '6')],
        'userTrades' => fn (Request $request): array => str_contains($request->url(), 'startTime') ? [] : [
            ['orderId' => 1, 'side' => 'BUY', 'qty' => '10', 'price' => '1.60', 'time' => $now - 5000, 'positionSide' => 'LONG'],
            ['orderId' => 7, 'side' => 'SELL', 'qty' => '2', 'price' => '1.65', 'time' => $now - 3000, 'positionSide' => 'LONG'],
            ['orderId' => 8, 'side' => 'SELL', 'qty' => '2', 'price' => '1.65', 'time' => $now - 2000, 'positionSide' => 'LONG'],
        ],
        'allOrders' => [['orderId' => 1, 'type' => 'MARKET'], ['orderId' => 7, 'type' => 'LIMIT'], ['orderId' => 8, 'type' => 'LIMIT']],
    ]);
    $report = new RecoveryReport;

    RecovererResolver::for($account, $report)->run();

    $position = Position::query()->where('account_id', $account->id)->sole();

    expect($report->positionsFailed)->toBe(0)
        ->and($position->orders()->where('type', 'PROFIT-LIMIT')->pluck('status')->all())->toBe(['CANCELLED', 'CANCELLED'])
        ->and((float) $position->executedQuantity(lessExits: true))->toBe(6.0);
});

it('recovers a position with two filled entries on every exchange', function (string $exchange): void {
    $account = recoveryAccount($exchange);
    $now = now()->getTimestampMs();
    fakeExchange(match ($exchange) {
        'bybit' => [
            '/v5/position/list' => ['retCode' => 0, 'result' => ['list' => [['symbol' => 'APEUSDT', 'side' => 'Buy', 'size' => '10', 'avgPrice' => '1.5', 'leverage' => '5', 'createdTime' => (string) $now]]]],
            '/v5/execution/list' => ['retCode' => 0, 'result' => ['list' => [
                ['symbol' => 'APEUSDT', 'orderId' => 'b', 'side' => 'Buy', 'execQty' => '5', 'execPrice' => '1.4', 'execTime' => (string) ($now - 1000)],
                ['symbol' => 'APEUSDT', 'orderId' => 'a', 'side' => 'Buy', 'execQty' => '5', 'execPrice' => '1.6', 'execTime' => (string) ($now - 5000)],
            ]]],
        ],
        'kucoin' => [
            '/api/v1/positions' => ['code' => '200000', 'data' => [['symbol' => 'APEUSDTM', 'isOpen' => true, 'currentQty' => 10, 'avgEntryPrice' => '1.5', 'realLeverage' => 5]]],
            '/api/v1/fills' => ['code' => '200000', 'data' => ['items' => [
                ['symbol' => 'APEUSDTM', 'orderId' => 'b', 'side' => 'buy', 'size' => '5', 'price' => '1.4', 'tradeTime' => $now - 1000],
                ['symbol' => 'APEUSDTM', 'orderId' => 'a', 'side' => 'buy', 'size' => '5', 'price' => '1.6', 'tradeTime' => $now - 5000],
            ]]],
        ],
        'bitget' => [
            'position' => ['code' => '00000', 'data' => [['symbol' => 'APEUSDT', 'total' => '10', 'holdSide' => 'long', 'openPriceAvg' => '1.5', 'breakEvenPrice' => '1.5', 'leverage' => '5', 'cTime' => (string) $now]]],
            'fills' => ['code' => '00000', 'data' => ['fillList' => [
                ['symbol' => 'APEUSDT', 'orderId' => 'b', 'side' => 'buy', 'tradeSide' => 'open', 'baseVolume' => '5', 'price' => '1.4', 'cTime' => (string) ($now - 1000)],
                ['symbol' => 'APEUSDT', 'orderId' => 'a', 'side' => 'buy', 'tradeSide' => 'open', 'baseVolume' => '5', 'price' => '1.6', 'cTime' => (string) ($now - 5000)],
            ]]],
            '' => ['code' => '00000', 'data' => []],
        ],
    });
    $report = new RecoveryReport;

    RecovererResolver::for($account, $report)->run();

    $position = Position::query()->where('account_id', $account->id)->sole();

    expect($position->orders()->orderBy('exchange_order_id')->pluck('type', 'exchange_order_id')->all())->toBe(['a' => 'MARKET', 'b' => 'LIMIT'])
        ->and((float) $position->opening_price)->toBe(1.6);
})->with(['bybit', 'kucoin', 'bitget']);

it('leaves the own positions of the customer alone on a shared account', function (bool $shared, array $recovered): void {
    $account = recoveryAccount(tokens: ['APE', 'DOGE'], attributes: ['allow_other_positions' => $shared, 'allow_other_orders' => $shared]);
    $order = ['type' => 'LIMIT', 'side' => 'SELL', 'positionSide' => 'LONG', 'reduceOnly' => true, 'status' => 'NEW', 'price' => '2', 'origQty' => '10'];
    fakeExchange([
        'positionRisk' => [binancePosition('APEUSDT', '10'), binancePosition('DOGEUSDT', '10')],
        'openOrders' => fn (Request $request): array => str_contains($request->url(), 'APEUSDT')
            ? [[...$order, 'orderId' => 1, 'symbol' => 'APEUSDT', 'clientOrderId' => (string) Str::uuid()]]
            : [[...$order, 'orderId' => 2, 'symbol' => 'DOGEUSDT', 'clientOrderId' => 'web_a1b2c3']],
    ]);
    $report = new RecoveryReport;

    RecovererResolver::for($account, $report)->run();

    expect(Position::query()->where('account_id', $account->id)->orderBy('parsed_trading_pair')->pluck('parsed_trading_pair')->all())->toBe($recovered)
        ->and($report->positionsSkipped)->toBe(2 - count($recovered))
        ->and(str_contains(implode(' ', $report->warnings), 'DOGEUSDT'))->toBe($shared);
})->with([
    'shared account' => [true, ['APEUSDT']],
    'account of the bot only' => [false, ['APEUSDT', 'DOGEUSDT']],
]);

it('does not call a position foreign when its orders cannot be read', function (): void {
    $account = recoveryAccount(attributes: ['allow_other_positions' => true, 'allow_other_orders' => true]);
    fakeExchange([
        'positionRisk' => [binancePosition('APEUSDT', '10')],
        'openOrders' => fn () => Http::response(['code' => -1000, 'msg' => 'Unknown'], 400),
    ]);
    $report = new RecoveryReport;

    RecovererResolver::for($account, $report)->run();

    expect(Position::query()->count())->toBe(0)
        ->and($report->positionsSkipped)->toBe(0)
        ->and($report->positionsFailed)->toBe(1);
});

it('reads all positions when one contract has an unknown name', function (string $mapper, array $body, array $keys): void {
    $positions = (new $mapper)->resolveQueryPositionsResponse(new Response(200, [], json_encode($body)));

    expect(array_keys($positions))->toBe($keys);
})->with([
    'binance' => [BinanceApiDataMapper::class, [
        ['symbol' => 'BTCUSDT_261225', 'positionAmt' => '1', 'positionSide' => 'LONG'],
        ['symbol' => 'APEUSDT', 'positionAmt' => '1', 'positionSide' => 'LONG'],
    ], ['BTCUSDT_261225:LONG', 'APEUSDT:LONG']],
    'bybit' => [BybitApiDataMapper::class, ['result' => ['list' => [
        ['symbol' => 'BTC-26DEC26', 'side' => 'Buy', 'size' => '1'],
        ['symbol' => 'APEUSDT', 'side' => 'Buy', 'size' => '1'],
    ]]], ['BTC-26DEC26:LONG', 'APEUSDT:LONG']],
    'kucoin' => [KucoinApiDataMapper::class, ['data' => [
        ['symbol' => 'XBTMZ26', 'isOpen' => true, 'currentQty' => 1],
        ['symbol' => 'APEUSDTM', 'isOpen' => true, 'currentQty' => 1],
    ]], ['XBTMZ26:LONG', 'APEUSDTM:LONG']],
]);

it('keeps the error halt when the request history cannot be read', function (): void {
    $cooldown = app(TradingCooldown::class);
    $cooldown->enter('exchange_error_storm', []);
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_contains($sql, 'api_request_logs')) {
            throw new RuntimeException('history is away');
        }
    });

    $this->artisan('kraite:cron-check-drifts')->run();

    expect(Kraite::query()->find(1)->allow_opening_positions)->toBeFalse()
        ->and($cooldown->activeIncidentTrigger())->toBe('exchange_error_storm');
});

it('does not call a position broken while one of its orders is corrected', function (string $job): void {
    $account = recoveryAccount();
    $position = Position::factory()->long()->create([
        'account_id' => $account->id,
        'exchange_symbol_id' => ExchangeSymbol::query()->where('token', 'APE')->value('id'),
        'status' => 'active',
        'total_limit_orders' => 1,
    ]);
    Steps::usingPrefix('trading', fn () => Step::create([
        'class' => $job,
        'queue' => 'positions',
        'relatable_type' => $position->getMorphClass(),
        'relatable_id' => $position->id,
        'arguments' => ['positionId' => $position->id],
        'block_uuid' => (string) Str::uuid(),
        'index' => 1,
    ]));

    $this->artisan('kraite:cron-check-drifts --skip-engine-health')->run();

    expect(Kraite::query()->find(1)->allow_opening_positions)->toBeTrue();
})->with([PrepareOrderCorrectionJob::class, BitgetPrepareOrderCorrectionJob::class]);

it('leaves a pause of somebody else in place after a table clean-up', function (?string $before, ?string $during, ?string $left): void {
    MaintenanceMode::resumeAllStepsDispatch();
    if ($before !== null) {
        MaintenanceMode::pauseStepsDispatch($before);
    }
    DB::connection()->beforeExecuting(function (string $sql) use ($during): void {
        if (str_starts_with($sql, 'OPTIMIZE')) {
            expect(MaintenanceMode::isStepsDispatchPaused())->toBeTrue();
            if ($during !== null) {
                MaintenanceMode::pauseStepsDispatch($during);
            }
            throw new RuntimeException('not in a test');
        }
    });

    try {
        $this->artisan('kraite:cron-optimize-breadcrumb-tables --table=model_logs')->run();
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('not in a test');
    }

    expect(MaintenanceMode::stepsDispatchPauseInfo()['reason'] ?? null)->toBe($left);
})->with([
    'no other pause' => [null, null, null],
    'paused before' => ['deployment', null, 'deployment'],
    'paused meanwhile' => [null, 'deployment', 'deployment'],
]);

it('waits for running trading work before a table clean-up', function (): void {
    foreach (['', 'trading'] as $prefix) {
        Steps::usingPrefix($prefix, function (): void {
            $step = Step::create(['class' => 'Job', 'queue' => 'positions', 'arguments' => [], 'block_uuid' => (string) Str::uuid(), 'index' => 1]);
            Step::query()->whereKey($step->id)->update(['state' => Running::class]);
        });
    }

    $command = new OptimizeBreadcrumbTablesCommand;

    expect((new ReflectionMethod($command, 'activeSteps'))->invoke($command))->toBe(2);
});

it('writes the safety copy to a private folder of the application', function (): void {
    config(['database.connections.mysql.port' => 3399]);
    $command = new RecoverPositionsCommand;
    $path = (new ReflectionMethod($command, 'snapshotPath'))->invoke($command);
    $dump = (new ReflectionMethod($command, 'snapshotCommand'))->invoke($command, $path);

    expect($path)->toStartWith(storage_path('app/private'))
        ->and($dump)->toContain('3399')->not->toContain('/dev/null');
});
