<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ApiSystem;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\Position;
use Kraite\Core\Models\Symbol;
use Kraite\Core\Observers\ExchangeSymbolObserver;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    ExchangeSymbolObserver::resetBinanceSystemIdCache();
    Kraite::query()->updateOrCreate(['id' => 1], ['email' => 'admin@example.test', 'timeframes' => ['1h', '4h']]);
});

/** @param array<string, mixed> $attributes */
function signalSymbol(string $token, int $apiSystemId, array $attributes = []): ExchangeSymbol
{
    $symbol = Symbol::query()->firstWhere('token', $token) ?? Symbol::factory()->create(['token' => $token]);

    return ExchangeSymbol::factory()->create(array_merge([
        'token' => $token,
        'quote' => 'USDT',
        'symbol_id' => $symbol->id,
        'api_system_id' => $apiSystemId,
        'overlaps_with_binance' => true,
        'is_manually_enabled' => true,
        'was_backtesting_approved' => true,
        'is_marked_for_delisting' => false,
        'has_no_indicator_data' => false,
        'has_price_trend_misalignment' => false,
        'has_early_direction_change' => false,
        'has_invalid_indicator_direction' => false,
        'api_statuses' => ['cmc_api_called' => true, 'taapi_verified' => true, 'has_taapi_data' => true],
        'direction' => 'LONG',
        'indicators_timeframe' => '1h',
        'min_notional' => 10.0,
        'tick_size' => 0.0001,
        'price_precision' => 4,
        'quantity_precision' => 2,
        'leverage_brackets' => [['bracket' => 1, 'initialLeverage' => 50, 'notionalCap' => 100000, 'maintMarginRatio' => 0.01]],
        'btc_correlation_rolling' => ['1h' => -0.5],
        'btc_correlation_pearson' => ['1h' => -0.5],
        'btc_correlation_spearman' => ['1h' => -0.5],
        'btc_elasticity_long' => ['1h' => 1.0],
        'btc_elasticity_short' => ['1h' => -1.0],
    ], $attributes));
}

it('sends the correlation stability of a Binance pair to the other exchanges', function (): void {
    $binance = ApiSystem::factory()->exchange()->create(['canonical' => 'binance']);
    $bitget = ApiSystem::factory()->exchange()->create(['canonical' => 'bitget']);
    $source = signalSymbol('SOL', $binance->id);
    $sibling = signalSymbol('SOL', $bitget->id);

    $source->update(['btc_correlation_stability' => ['1h' => 0.42]]);

    expect($sibling->fresh()->btc_correlation_stability)->toBe(['1h' => 0.42]);
});

it('opens nothing on a strict account while the Bitcoin signal is incomplete', function (?string $timeframe, ?bool $restricted, int $expected): void {
    $binance = ApiSystem::factory()->exchange()->create(['canonical' => 'binance']);
    $account = Account::factory()->create([
        'api_system_id' => $binance->id,
        'trading_quote' => 'USDT',
        'can_trade' => true,
        'use_btc_bias_restriction' => $restricted,
    ]);
    signalSymbol('BTC', $binance->id, ['direction' => 'LONG', 'indicators_timeframe' => $timeframe]);
    signalSymbol('SOL', $binance->id);
    Position::factory()->create([
        'account_id' => $account->id,
        'status' => 'new',
        'direction' => 'LONG',
        'exchange_symbol_id' => null,
    ]);

    $account->assignBestTokenToNewPositions();

    expect($account->positions()->count())->toBe($expected);
})->with([
    'strict without a timeframe' => [null, true, 0],
    'relaxed without a timeframe' => [null, false, 1],
]);

it('reads a stored price without rounding it', function (): void {
    $pair = signalSymbol('PEPE', ApiSystem::factory()->exchange()->create(['canonical' => 'binance'])->id);

    $pair->storeMarkPriceSnapshot('7.77');
    expect($pair->fresh()->mark_price)->toBe('7.77000000');

    $pair->storeMarkPriceSnapshot('123456789012.12345678');
    expect($pair->fresh()->mark_price)->toBe('123456789012.12345678');

    $pair->priceRow()->update(['mark_price' => null]);
    DB::table('exchange_symbols')->where('id', $pair->id)->update(['mark_price' => '0.000000126']);
    expect($pair->fresh()->mark_price)->toBe('0.000000126');
});

it('reads only the known correlation series', function (?string $stored, string $expected): void {
    Kraite::query()->update(['td_correlation_type' => $stored]);

    expect(Kraite::correlationType())->toBe($expected);
})->with([
    'stored value' => ['spearman', 'spearman'],
    'nothing stored' => [null, 'rolling'],
    'unknown value' => ["x'), 1", 'rolling'],
]);
