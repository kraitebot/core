<?php

declare(strict_types=1);

namespace Kraite\Core\Support\Backtest\Concerns;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Kraite\Core\Models\ExchangeSymbol;

/** The candle row and the idempotent write shared by the backtest importers. */
trait StoresCandles
{
    use ChecksTimeframe;

    /**
     * @param  array{open: string, high: string, low: string, close: string, volume: string}  $prices
     * @return array{exchange_symbol_id: int, timeframe: string, open: string, high: string, low: string, close: string, volume: string, timestamp: int, candle_time_utc: string, candle_time_local: string, created_at: CarbonInterface, updated_at: CarbonInterface}
     */
    private function candleRow(ExchangeSymbol $symbol, string $timeframe, int $timestamp, array $prices, CarbonInterface $now): array
    {
        $time = Carbon::createFromTimestamp($timestamp, 'UTC');
        $timeZone = config('app.timezone', 'UTC');
        if (! is_string($timeZone) && ! is_int($timeZone) && ! $timeZone instanceof DateTimeZone) {
            $timeZone = 'UTC';
        }

        return [
            'exchange_symbol_id' => $symbol->id,
            'timeframe' => $timeframe,
            'open' => $prices['open'],
            'high' => $prices['high'],
            'low' => $prices['low'],
            'close' => $prices['close'],
            'volume' => $prices['volume'],
            'timestamp' => $timestamp,
            'candle_time_utc' => $time->format('Y-m-d H:i:s'),
            'candle_time_local' => $time->copy()->setTimezone($timeZone)->format('Y-m-d H:i:s'),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * Keyed by the unique (exchange_symbol_id, timeframe, timestamp) index,
     * so importing the same candles again changes nothing.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function storeCandles(array $rows): int
    {
        DB::table('candles')->upsert(
            $rows,
            ['exchange_symbol_id', 'timeframe', 'timestamp'],
            ['open', 'high', 'low', 'close', 'volume', 'candle_time_utc', 'candle_time_local', 'updated_at']
        );

        return count($rows);
    }
}
