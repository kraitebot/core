<?php

declare(strict_types=1);

use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Support\Math;
use Kraite\Core\Trading\Kraite;

uses(Tests\TestCase::class);

/** @param array<string, mixed> $attributes */
function limitSymbol(array $attributes = []): ExchangeSymbol
{
    return (new ExchangeSymbol)->forceFill(array_merge([
        'token' => 'LIMIT', 'price_precision' => 2, 'quantity_precision' => 2, 'tick_size' => '0.05',
        'min_price' => '9.98', 'max_price' => null, 'min_notional' => '5', 'mark_price' => null,
        'percentage_gap_long' => '5', 'percentage_gap_short' => '5',
    ], $attributes));
}

it('never formats an order price below the symbol minimum', function (): void {
    $symbol = limitSymbol();

    expect(Math::cmp(Kraite::calculateLimitOrdersData(1, 'LONG', '10', '10', $symbol, [2])[0]['price'], '10'))->toBe(0)
        ->and(Math::cmp(Kraite::calculateStopLossOrder('LONG', '10', '5', '10', $symbol)['price'], '10'))->toBe(0)
        ->and(Math::cmp(Kraite::calculateProfitOrder('SHORT', '10', '5', '10', $symbol)['price'], '10'))->toBe(0);
});

it('keeps flooring prices that stay above the minimum', function (): void {
    $symbol = limitSymbol(['min_price' => '1']);

    expect(Math::cmp(Kraite::calculateStopLossOrder('LONG', '10.09', '5', '10', $symbol)['price'], '9.55'))->toBe(0);
});
