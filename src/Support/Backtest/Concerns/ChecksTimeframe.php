<?php

declare(strict_types=1);

namespace Kraite\Core\Support\Backtest\Concerns;

use InvalidArgumentException;
use Kraite\Core\Enums\BacktestTimeframe;

trait ChecksTimeframe
{
    private function assertSupportedTimeframe(string $timeframe): void
    {
        if (BacktestTimeframe::tryFrom($timeframe) === null) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported timeframe "%s". Allowed: %s.',
                $timeframe,
                implode(', ', BacktestTimeframe::values())
            ));
        }
    }
}
