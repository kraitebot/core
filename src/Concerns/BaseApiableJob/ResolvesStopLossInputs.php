<?php

declare(strict_types=1);

namespace Kraite\Core\Concerns\BaseApiableJob;

use Kraite\Core\Support\TpSlResolver;

/**
 * The two inputs of a stop-loss price, shared by every job that places one:
 * the price it is measured from and the percentage it lies away.
 */
trait ResolvesStopLossInputs
{
    /**
     * Resolve the anchor price for the stop-loss calculation.
     *
     *   total_limit_orders === 0  → opening_price (MARKET fill, simple-trade mode)
     *   total_limit_orders >= 1   → lastLimitOrder()->price (deepest DCA rung)
     *
     * Returns null when the relevant anchor isn't available yet — the caller
     * (`startOrFail`) treats that as "not ready" rather than throwing on a
     * downstream null deref inside `computeApiable`.
     */
    public function resolveAnchorPrice(): ?string
    {
        if ((int) $this->position->total_limit_orders === 0) {
            $opening = $this->position->opening_price;

            if ($opening === null || $opening === '') {
                return null;
            }

            return (string) $opening;
        }

        $lastLimitOrder = $this->position->lastLimitOrder();

        if ($lastLimitOrder === null) {
            return $this->anchorWithoutLadder();
        }

        return (string) $lastLimitOrder->price;
    }

    /**
     * Resolve the SL percentage. Prefer the position-level snapshot set
     * by PreparePositionDataJob; fall back to a live resolve through the
     * same TpSlResolver if the snapshot is missing — same answer the
     * resolver would have produced at prepare-time, just deferred. Keeps
     * SL placement working across pre-migration positions and any future
     * worker-cache mismatch where PrepareJob ran old code.
     */
    public function resolveStopLossPercentage(): ?string
    {
        $snapshot = $this->position->stop_market_percentage;
        if ($snapshot !== null && $snapshot !== '') {
            return (string) $snapshot;
        }

        $account = $this->position->account;
        if ($account->stop_market_initial_percentage === null) {
            return null;
        }

        return TpSlResolver::resolve(
            symbolValue: $this->position->exchangeSymbol?->stop_market_percentage,
            accountOverride: (bool) $account->override_sl,
            accountValue: (string) $account->stop_market_initial_percentage,
        );
    }

    /**
     * The anchor while the ladder that should supply it does not exist yet.
     */
    protected function anchorWithoutLadder(): ?string
    {
        return null;
    }
}
