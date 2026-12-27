<?php

declare(strict_types=1);

namespace Kraite\Core\Jobs\Lifecycles\Position\Kucoin;

use Kraite\Core\Jobs\Lifecycles\Order\PlaceLimitOrdersJob as PlaceLimitOrdersLifecycle;
use Kraite\Core\Jobs\Lifecycles\Order\PlaceMarketOrderJob as PlaceMarketOrderLifecycle;
use Kraite\Core\Jobs\Lifecycles\Order\PlaceProfitOrderJob as PlaceProfitOrderLifecycle;
use Kraite\Core\Jobs\Lifecycles\Order\PlaceStopLossOrderJob as PlaceStopLossOrderLifecycle;
use Kraite\Core\Jobs\Lifecycles\Position\ActivatePositionJob as ActivatePositionLifecycle;
use Kraite\Core\Jobs\Lifecycles\Position\DetermineLeverageJob as DetermineLeverageLifecycle;
use Kraite\Core\Jobs\Lifecycles\Position\DispatchPositionJob as BaseDispatchPositionJob;
use Kraite\Core\Jobs\Lifecycles\Position\PreparePositionDataJob as PreparePositionDataLifecycle;
use Kraite\Core\Jobs\Lifecycles\Position\SetLeverageJob as SetLeverageLifecycle;
use Kraite\Core\Jobs\Lifecycles\Position\SetMarginModeJob as SetMarginModeLifecycle;
use Kraite\Core\Jobs\Lifecycles\Position\VerifyOrderNotionalJob as VerifyOrderNotionalLifecycle;
use Kraite\Core\Jobs\Lifecycles\Position\VerifyTradingPairNotOpenJob as VerifyTradingPairNotOpenLifecycle;

/**
 * DispatchPositionJob (Orchestrator) - KuCoin
 *
 * Orchestrator that creates step(s) for dispatching a position to KuCoin.
 *
 * Flow:
 * • Step 1: VerifyTradingPairNotOpenJob - Verify pair not already open (showstopper)
 * • Step 2: SetMarginModeJob - Set margin mode (isolated/cross)
 * • Step 3: PreparePositionDataJob - Populate margin, indicators (no leverage)
 * • Step 4: DetermineLeverageJob - Determine optimal leverage based on margin and brackets
 * • Step 5: SetLeverageJob - Set leverage on exchange
 * • Step 6: VerifyOrderNotionalJob - Fetch mark price, validate notional
 * • Step 7: PlaceMarketOrderJob - Place market entry order
 * • Step 8: PlaceLimitOrdersJob - Place limit ladder orders (parallel)
 * • Step 9: PlaceStopLossOrderJob - Place stop-loss FIRST (protects position before TP can fire)
 * • Step 10: PlaceProfitOrderJob - Place take-profit order
 * • Step 11: ActivatePositionJob - Validate orders, set status='active'
 */
final class DispatchPositionJob extends BaseDispatchPositionJob
{
    public function compute()
    {
        return $this->openThrough([
            VerifyTradingPairNotOpenLifecycle::class,
            SetMarginModeLifecycle::class,
            PreparePositionDataLifecycle::class,
            DetermineLeverageLifecycle::class,
            SetLeverageLifecycle::class,
            VerifyOrderNotionalLifecycle::class,
            PlaceMarketOrderLifecycle::class,
            PlaceLimitOrdersLifecycle::class,
            // Stop-loss before take-profit — see Binance variant for the full
            // rationale. TL;DR: placing the SL before the TP turns a TOCTOU
            // race into an invariant, since the SL is a conditional algo that
            // can't fire at placement time.
            PlaceStopLossOrderLifecycle::class,
            PlaceProfitOrderLifecycle::class,
            ActivatePositionLifecycle::class,
        ]);
    }
}
