<?php

declare(strict_types=1);

namespace Kraite\Core\Support\MarketRegime;

use Kraite\Core\Enums\BscsStaleness;
use Kraite\Core\Models\Account;
use Kraite\Core\Support\MarketRegime\ValueObjects\BscsPositionAvailability;
use Kraite\Core\Support\MarketRegime\ValueObjects\BscsPositionCaps;

/**
 * Calculates account-specific directional position caps and availability.
 */
final readonly class BscsPositionPolicy
{
    public function __construct(
        private Account $account,
        private BscsState $state,
    ) {}

    public function max(): BscsPositionCaps
    {
        // Same rule as the opening gate: a score past the hard-stale limit is
        // treated like a score that was never computed. Otherwise an old
        // Critical score would hold the cap at zero with no way out.
        $score = $this->state->staleness() === BscsStaleness::StaleHard ? null : $this->state->score();
        $ratio = RegimeCountMultiplier::for($score);
        $maximumLongs = $this->accountMaximum('total_positions_long');
        $maximumShorts = $this->accountMaximum('total_positions_short');

        return new BscsPositionCaps(
            maximumLongs: $maximumLongs,
            maximumShorts: $maximumShorts,
            effectiveLongs: (int) floor($maximumLongs * $ratio),
            effectiveShorts: (int) floor($maximumShorts * $ratio),
            ratio: $ratio,
        );
    }

    public function available(
        int $exchangeLongs,
        int $exchangeShorts,
        int $databaseLongs,
        int $databaseShorts,
    ): BscsPositionAvailability {
        $caps = $this->max();

        return new BscsPositionAvailability(
            maximumLongs: $caps->effectiveLongs(),
            maximumShorts: $caps->effectiveShorts(),
            currentLongs: max($exchangeLongs, $databaseLongs),
            currentShorts: max($exchangeShorts, $databaseShorts),
        );
    }

    private function accountMaximum(string $attribute): int
    {
        $value = $this->account->getAttribute($attribute);

        return is_numeric($value) ? (int) $value : 0;
    }
}
