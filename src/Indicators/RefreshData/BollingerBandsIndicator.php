<?php

declare(strict_types=1);

namespace Kraite\Core\Indicators\RefreshData;

use Kraite\Core\Abstracts\BaseIndicator;
use Kraite\Core\Contracts\Indicators\DirectionIndicator;
use Kraite\Core\Models\Candle;

/**
 * Bollinger Bands Indicator
 *
 * Measures volatility and price position relative to bands.
 *
 * TAAPI Response (with results=2):
 * {"valueUpperBand": [older, newer], "valueMiddleBand": [older, newer], "valueLowerBand": [older, newer]}
 *
 * The response holds no price, so the close of the same candle is read from
 * the stored candles. No stored candle means no signal.
 *
 * Logic:
 * - LONG: Price near or below lower band (oversold / mean reversion)
 * - SHORT: Price near or above upper band (overbought / mean reversion)
 * - null: Price within bands, no clear signal
 */
final class BollingerBandsIndicator extends BaseIndicator implements DirectionIndicator
{
    public string $endpoint = 'bbands';

    public function conclusion(): ?string
    {
        return $this->direction();
    }

    public function direction(): ?string
    {
        $upper = $this->data['valueUpperBand'] ?? null;
        $lower = $this->data['valueLowerBand'] ?? null;

        if (! is_array($upper) || ! is_array($lower)) {
            return null;
        }

        if (count($upper) < 2 || count($lower) < 2) {
            return null;
        }

        $currUpper = $upper[1];
        $currLower = $lower[1];

        if ($currUpper === null || $currLower === null) {
            return null;
        }

        $bandWidth = $currUpper - $currLower;

        if ($bandWidth <= 0) {
            return null;
        }

        $close = $this->closeOfCurrentCandle();

        if ($close === null) {
            return null;
        }

        // Lower 25% of band range → LONG (near lower band)
        // Upper 25% of band range → SHORT (near upper band)
        $position = ($close - $currLower) / $bandWidth;

        if ($position <= 0.25) {
            return 'LONG';
        }

        if ($position >= 0.75) {
            return 'SHORT';
        }

        return null;
    }

    private function closeOfCurrentCandle(): ?float
    {
        $timestamp = $this->data['timestamp'][1] ?? null;

        if ($timestamp === null) {
            return null;
        }

        $close = Candle::query()
            ->where('exchange_symbol_id', $this->exchangeSymbol->id)
            ->where('timeframe', $this->parameters['interval'])
            ->where('timestamp', (int) $timestamp)
            ->value('close');

        return $close === null ? null : (float) $close;
    }
}
