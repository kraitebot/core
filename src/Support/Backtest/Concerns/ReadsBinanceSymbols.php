<?php

declare(strict_types=1);

namespace Kraite\Core\Support\Backtest\Concerns;

use InvalidArgumentException;
use Kraite\Core\Models\ExchangeSymbol;

trait ReadsBinanceSymbols
{
    /**
     * Binance's own name of the pair (e.g. "BTCUSDT"): uppercase, no slash.
     */
    private function binanceApiSymbol(ExchangeSymbol $symbol): string
    {
        return mb_strtoupper($symbol->token.$symbol->quote);
    }

    private function assertBinanceSymbol(ExchangeSymbol $symbol): void
    {
        $canonical = $symbol->apiSystem->canonical ?? null;
        if ($canonical !== 'binance') {
            throw new InvalidArgumentException(sprintf(
                '%s only supports Binance symbols — got "%s".',
                class_basename(self::class),
                $canonical ?? 'unknown'
            ));
        }
    }
}
