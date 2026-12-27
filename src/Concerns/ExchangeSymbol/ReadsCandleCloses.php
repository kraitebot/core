<?php

declare(strict_types=1);

namespace Kraite\Core\Concerns\ExchangeSymbol;

use Illuminate\Support\Facades\Cache;
use Kraite\Core\Models\Candle;

/**
 * Closing prices of the newest candles, oldest first. Correlation and
 * elasticity are multiplied in the token score, so both must describe the
 * same, most recent window.
 */
trait ReadsCandleCloses
{
    /**
     * BTC candles are identical across every job running in the same tick
     * (hundreds per minute hammering the same rows). Cache per
     * (exchange_symbol, timeframe, window) for a short TTL so one query
     * serves the whole batch.
     *
     * @return array<int, float> timestamp => close
     */
    private function fetchSharedCandleCloses(int $exchangeSymbolId, string $timeframe, int $windowSize): array
    {
        return Cache::remember(
            "btc_candle_closes:{$exchangeSymbolId}:{$timeframe}:{$windowSize}",
            30,
            fn (): array => $this->fetchCandleCloses($exchangeSymbolId, $timeframe, $windowSize)
        );
    }

    /**
     * Fetch close prices for a symbol/timeframe window, keyed by timestamp and
     * sorted chronologically. Returns [timestamp => close] so callers can pair
     * series in O(1) via array access instead of Collection::firstWhere scans.
     *
     * @return array<int|string, float>
     */
    private function fetchCandleCloses(int $exchangeSymbolId, string $timeframe, int $windowSize): array
    {
        $rows = Candle::query()
            ->where('exchange_symbol_id', $exchangeSymbolId)
            ->where('timeframe', $timeframe)
            ->orderBy('timestamp', 'desc')
            ->limit($windowSize)
            ->get(['timestamp', 'close']);

        $closes = [];
        foreach ($rows as $row) {
            $closes[$row->timestamp] = (float) $row->close;
        }

        // Restore chronological order so downstream sliding-window logic
        // treats the array as oldest → newest.
        ksort($closes);

        return $closes;
    }
}
