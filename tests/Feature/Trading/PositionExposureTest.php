<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Kraite\Core\Jobs\Atomic\Order\CalculateWapAndModifyProfitOrderJob;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ApiSystem;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Models\Order;
use Kraite\Core\Models\Position;
use Kraite\Core\Support\Math;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    $this->freezeTime();
    resetKraiteTestEnvironment();
});

function exposurePosition(string $canonical = 'binance'): Position
{
    $token = 'EXPO'.Str::upper(Str::random(6));
    config(['kraite.freeze.marker_path' => storage_path('framework/testing/'.$token)]);
    $system = ApiSystem::factory()->create(['canonical' => $canonical, 'name' => $token]);
    $account = Account::factory()->create(['name' => $token, 'api_system_id' => $system->id, 'binance_api_key' => 'test', 'binance_api_secret' => 'test']);
    $symbol = ExchangeSymbol::factory()->create(['token' => $token, 'api_system_id' => $system->id, 'price_precision' => 2, 'quantity_precision' => 2, 'tick_size' => '0.01']);

    return Position::factory()->long()->create(['account_id' => $account->id, 'exchange_symbol_id' => $symbol->id, 'status' => 'closing', 'opening_price' => '100', 'quantity' => '10', 'total_limit_orders' => 2]);
}

/** @param array<string, mixed> $attributes */
function exposureOrder(Position $position, string $type, array $attributes = []): Order
{
    return Order::createForPosition(array_merge([
        'position_id' => $position->id, 'type' => $type,
        'side' => in_array($type, ['MARKET', 'LIMIT'], true) ? 'BUY' : 'SELL',
        'status' => 'FILLED', 'quantity' => '10', 'price' => '100',
    ], $attributes));
}

it('closes only what is left after a partial exit', function (string $type): void {
    $position = exposurePosition();
    exposureOrder($position, 'MARKET');
    exposureOrder($position, $type, ['status' => 'CANCELLED', 'filled_quantity' => '4']);

    expect($position->buildCloseOrderAttributes()['quantity'])->toBe('6.00000000');
})->with(['PROFIT-LIMIT', 'PROFIT-MARKET', 'STOP-MARKET', 'MARKET-CANCEL']);

it('keeps the full entry size when nothing or everything has left', function (?string $filled): void {
    $position = exposurePosition();
    exposureOrder($position, 'MARKET');
    exposureOrder($position, 'PROFIT-LIMIT', ['status' => $filled === null ? 'NEW' : 'FILLED', 'filled_quantity' => $filled]);

    expect($position->buildCloseOrderAttributes()['quantity'])->toBe('10.00000000');
})->with([null, '10']);

it('refreshes a working take-profit before sizing the close and still closes when that read fails', function (bool $readFails, string $expected): void {
    $position = exposurePosition();
    $pair = $position->exchangeSymbol->parsed_trading_pair;
    exposureOrder($position, 'MARKET', ['exchange_order_id' => 'entry']);
    exposureOrder($position, 'PROFIT-LIMIT', ['status' => 'NEW', 'exchange_order_id' => 'profit']);
    $sent = null;
    Http::fake(function (Illuminate\Http\Client\Request $request) use (&$sent, $pair, $readFails) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $options = array_merge($query, $request->data());
        if ($request->method() === 'POST') {
            $sent = $options['quantity'];

            return Http::response(['orderId' => 'close', 'symbol' => $pair, 'type' => 'MARKET', 'side' => 'SELL', 'status' => 'FILLED', 'price' => '0', 'avgPrice' => '100', 'origQty' => $sent, 'executedQty' => $sent]);
        }
        if (($options['orderId'] ?? null) === 'profit') {
            return $readFails
                ? Http::response(['code' => -1121, 'msg' => 'Invalid symbol.'], 400)
                : Http::response(['orderId' => 'profit', 'symbol' => $pair, 'type' => 'LIMIT', 'side' => 'SELL', 'status' => 'PARTIALLY_FILLED', 'price' => '105', 'origQty' => '10', 'executedQty' => '3']);
        }

        return Http::response(['orderId' => 'close', 'symbol' => $pair, 'type' => 'MARKET', 'side' => 'SELL', 'status' => 'FILLED', 'price' => '0', 'avgPrice' => '100', 'origQty' => $sent, 'executedQty' => $sent]);
    });

    $position->apiClose();

    expect(Math::cmp((string) $sent, $expected))->toBe(0);
})->with(['read succeeds' => [false, '7'], 'read fails' => [true, '10']]);

it('names the order that has an invalid price when it isolates owned exposure', function (): void {
    $position = exposurePosition();
    $entry = exposureOrder($position, 'MARKET', ['price' => '0']);
    $job = new CalculateWapAndModifyProfitOrderJob($position->id);
    (function (): void {
        $this->positionQty = '20';
        $this->breakEvenPrice = '100';
    })->call($job);

    expect(fn () => (fn () => $this->capWapToOwnedExposure('10', 16))->call($job))
        ->toThrow(RuntimeException::class, "Executed entry #{$entry->id} has invalid price");
});

it('returns the size as text with and without an exchange snapshot', function (mixed $notional, string $expected): void {
    $position = exposurePosition();
    Kraite\Core\Models\Candle::factory()->create(['exchange_symbol_id' => $position->exchange_symbol_id, 'timeframe' => '5m', 'close' => '12.5', 'timestamp' => now()->timestamp, 'candle_time_utc' => now()]);
    if ($notional !== null) {
        $pair = $position->exchangeSymbol->parsed_trading_pair;
        Position::withoutEvents(fn () => $position->update(['parsed_trading_pair' => $pair]));
        Kraite\Core\Models\ApiSnapshot::storeFor($position->account, 'account-positions', [$pair.':'.($position->account->isHedgeMode() ? 'LONG' : 'BOTH') => ['symbol' => $pair, 'positionSide' => $position->account->isHedgeMode() ? 'LONG' : 'BOTH', 'positionAmt' => '10', 'notional' => $notional]]);
    }

    expect(Math::cmp($position->fresh()->size(), $expected))->toBe(0);
})->with(['no snapshot' => [null, '125'], 'text' => ['130.5', '130.5'], 'number' => [131.5, '131.5']]);

it('lists live stop-loss orders among the cancellable orders', function (): void {
    $position = exposurePosition();
    exposureOrder($position, 'STOP-MARKET', ['status' => 'NEW']);
    exposureOrder($position, 'MARKET');

    expect($position->orders()->cancellable()->pluck('type')->all())->toBe(['STOP-MARKET']);
});

it('marks only the deepest rung as last while no rung has an exchange id', function (): void {
    $position = exposurePosition();
    $shallow = exposureOrder($position, 'LIMIT', ['status' => 'NEW', 'quantity' => '20', 'reference_quantity' => '20', 'position_side' => 'LONG']);
    $deep = exposureOrder($position, 'LIMIT', ['status' => 'NEW', 'quantity' => '40', 'reference_quantity' => '40', 'position_side' => 'LONG']);

    expect($shallow->isLastLimitOrder())->toBeFalse()->and($deep->isLastLimitOrder())->toBeTrue();
});

it('skips a rejected rung when it looks for the next ladder price', function (): void {
    $position = exposurePosition();
    exposureOrder($position, 'LIMIT', ['status' => 'REJECTED', 'quantity' => '5', 'price' => '95']);
    exposureOrder($position, 'LIMIT', ['status' => 'NEW', 'quantity' => '20', 'price' => '90']);

    expect(Math::cmp((string) $position->nextPendingLimitOrderPrice(), '90'))->toBe(0)
        ->and($position->ordersForWAP()->pluck('status')->all())->toBe(['NEW']);
});
