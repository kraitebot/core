<?php

declare(strict_types=1);

namespace Kraite\Core\Jobs\Atomic\Order;

use Kraite\Core\Abstracts\BaseApiableJob;
use Kraite\Core\Abstracts\BaseExceptionHandler;
use Kraite\Core\Concerns\BaseApiableJob\ResolvesStopLossInputs;
use Kraite\Core\Models\Order;
use Kraite\Core\Models\Position;
use Kraite\Core\Trading\Kraite;
use Throwable;

/**
 * PlaceStopLossOrderJob (Atomic)
 *
 * Creates and places a stop-loss order on the exchange.
 *
 * Calculation:
 * - Anchor price: Last limit order price (highest rung index)
 * - Percentage: position.stop_market_percentage (snapshotted at PreparePositionDataJob via TpSlResolver)
 * - Quantity: position.quantity (stored for reference)
 * - Side: opposite of entry (LONG → SELL, SHORT → BUY)
 *
 * Flow:
 * 1. Query last limit order price from orders table
 * 2. Calculate stop price using Kraite::calculateStopLossOrder()
 * 3. Create Order record with type=STOP-MARKET
 * 4. Place order on exchange via apiPlace()
 * 5. doubleCheck() verifies order was accepted
 * 6. complete() sets reference_* fields
 *
 * Exchange-specific behavior:
 * - Binance: Uses closePosition=true (auto-closes entire position when
 *   triggered, regardless of quantity). No need to update stop-loss during WAP.
 * - Other exchanges: May use explicit quantity (TBD).
 */
final class PlaceStopLossOrderJob extends BaseApiableJob
{
    use ResolvesStopLossInputs;

    public Position $position;

    public ?Order $stopLossOrder = null;

    public function __construct(int $positionId)
    {
        $this->position = Position::findOrFail($positionId);
    }

    public function assignExceptionHandler(): void
    {
        $this->exceptionHandler = BaseExceptionHandler::make(
            $this->position->account->apiSystem->canonical
        )->withAccount($this->position->account);
    }

    public function relatable()
    {
        return $this->position;
    }

    /**
     * Verify position is ready for stop-loss order.
     *
     * On retry, restore $this->stopLossOrder from DB if a prior attempt already
     * placed it. Without this, a worker death between exchange-accept and
     * local reference-field commit would cause the next attempt to create a
     * fresh Order row and re-call apiPlace() — placing a duplicate SL on the
     * exchange. Same idempotency shape as PlaceMarketOrderJob and
     * PlaceLimitOrderJob.
     */
    public function startOrFail(): bool
    {
        // Position must be in an active status (opening, active, syncing, etc.)
        if (! in_array($this->position->status, $this->position->activeStatuses(), true)) {
            return false;
        }

        // Must have quantity
        if ($this->position->quantity === null) {
            return false;
        }

        // Must have a resolvable anchor price. In martingale mode the deepest
        // LIMIT rung is the worst-case fill we hedge against; in simple-trade
        // mode (total_limit_orders === 0) the MARKET fill is the only fill,
        // so `opening_price` is the canonical anchor instead.
        if ($this->resolveAnchorPrice() === null) {
            return false;
        }

        // SL percentage must resolve to a non-null value. Snapshot is the
        // canonical source; resolveStopLossPercentage() falls back to the
        // account default for positions opened before the snapshot column
        // existed (or for half-baked deploys).
        if ($this->resolveStopLossPercentage() === null) {
            return false;
        }

        // Idempotency: restore the existing active SL order if a prior
        // attempt placed one. CANCELLED/EXPIRED/REJECTED rows are excluded
        // because they represent prior attempts no longer on the book — a
        // fresh placement is required in that case.
        $existing = $this->position->orders()
            ->where('type', 'STOP-MARKET')
            ->whereIn('status', ['NEW', 'PARTIALLY_FILLED', 'FILLED'])
            ->latest('id')
            ->first();

        if ($existing !== null) {
            $this->stopLossOrder = $existing;
        }

        return true;
    }

    protected function anchorWithoutLadder(): ?string
    {
        if ($this->position->status !== 'opening'
            || $this->position->account->apiSystem->canonical !== 'binance'
            || $this->position->opening_price === null || $this->position->quantity === null) {
            return null;
        }

        $symbol = $this->position->exchangeSymbol;
        $ladder = Kraite::calculateLimitOrdersData(
            $this->position->total_limit_orders,
            $this->position->direction,
            $this->position->opening_price,
            $this->position->quantity,
            $symbol,
            $symbol->limit_quantity_multipliers,
        );

        return $ladder === [] ? null : $ladder[array_key_last($ladder)]['price'];
    }

    public function computeApiable()
    {
        // Retry path: a prior attempt already placed the SL. Skip
        // re-placement; doubleCheck() + complete() will run against the
        // existing order and finalise normally. Same shape as
        // PlaceMarketOrderJob.
        if ($this->stopLossOrder !== null && $this->stopLossOrder->exchange_order_id !== null) {
            return [
                'position_id' => $this->position->id,
                'order_id' => $this->stopLossOrder->id,
                'trading_pair' => $this->position->exchangeSymbol->parsed_trading_pair,
                'direction' => $this->position->direction,
                'side' => $this->stopLossOrder->side,
                'price' => $this->stopLossOrder->price,
                'quantity' => $this->stopLossOrder->quantity,
                'exchange_order_id' => $this->stopLossOrder->exchange_order_id,
                'message' => 'Stop-loss already placed on prior attempt — skipping re-placement',
            ];
        }

        $exchangeSymbol = $this->position->exchangeSymbol;
        $direction = $this->position->direction;
        $stopPercent = $this->resolveStopLossPercentage();

        // Side is opposite to close position
        $side = $direction === 'LONG' ? 'SELL' : 'BUY';

        // Anchor source depends on mode: martingale uses the deepest LIMIT
        // rung's scheduled price (worst-case projected fill); simple-trade
        // uses the MARKET fill price (the only fill in that mode).
        $anchorPrice = $this->resolveAnchorPrice();

        // Calculate stop-loss order data
        $stopLossData = Kraite::calculateStopLossOrder(
            direction: $direction,
            anchorPrice: $anchorPrice,
            stopPercent: $stopPercent,
            currentQty: $this->position->quantity,
            exchangeSymbol: $exchangeSymbol,
        );

        // Create Order record
        $this->stopLossOrder ??= Order::createForPosition([
            'position_id' => $this->position->id,
            'type' => 'STOP-MARKET',
            'status' => 'NEW',
            'side' => $side,
            'position_side' => $direction,
            'price' => $stopLossData['price'],
            'quantity' => $stopLossData['quantity'],
        ]);

        // Place on exchange
        $this->stopLossOrder->apiPlace();

        return [
            'position_id' => $this->position->id,
            'order_id' => $this->stopLossOrder->id,
            'trading_pair' => $exchangeSymbol->parsed_trading_pair,
            'direction' => $direction,
            'side' => $side,
            'price' => $this->stopLossOrder->price,
            'quantity' => $this->stopLossOrder->quantity,
            'anchor_price' => $anchorPrice,
            'stop_percentage' => $stopPercent,
            'message' => 'Stop-loss order placed on exchange',
        ];
    }

    /**
     * Verify the stop-loss order was accepted.
     */
    public function doubleCheck(): bool
    {
        if ($this->stopLossOrder === null) {
            return false;
        }

        $this->stopLossOrder->apiSync();
        $this->stopLossOrder->refresh();

        // Stop-loss order is accepted if status is NEW (waiting) or FILLED (triggered immediately)
        return in_array($this->stopLossOrder->status, ['NEW', 'PARTIALLY_FILLED', 'FILLED'], true);
    }

    /**
     * Set reference data from first sync.
     */
    public function complete(): void
    {
        if ($this->stopLossOrder === null) {
            return;
        }

        $this->stopLossOrder->updateSaving([
            'reference_price' => $this->stopLossOrder->price,
            'reference_quantity' => $this->stopLossOrder->quantity,
            'reference_status' => $this->stopLossOrder->status,
        ]);

        $this->position->appLog(
            event: 'stop_loss_placed',
            message: "Stop-loss order placed at \${$this->stopLossOrder->price}",
            metadata: [
                'order_id' => $this->stopLossOrder->id,
                'price' => $this->stopLossOrder->price,
                'quantity' => $this->stopLossOrder->quantity,
            ]
        );
    }

    /**
     * Handle exceptions during stop-loss order placement.
     */
    public function resolveException(Throwable $e): void
    {
        $this->position->updateSaving([
            'error_message' => 'Stop-loss order failed: '.$e->getMessage(),
        ]);
    }
}
