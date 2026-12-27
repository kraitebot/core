<?php

declare(strict_types=1);

namespace Kraite\Core\Jobs\Atomic\Order;

use Kraite\Core\Abstracts\BaseQueueableJob;
use Kraite\Core\Enums\OrderStatus;
use Kraite\Core\Models\Order;
use Kraite\Core\Models\Position;

/**
 * RearmFailedOrderCorrectionJob (Atomic)
 *
 * Resolve-exception step of the cancel+recreate correction workflow. That
 * workflow marks the cancellation as handled before the new order exists, so
 * a failure halfway would leave the position without its protection order.
 *
 * - The cancel went through and no replacement reached the exchange: the
 *   handled mark is removed, and the OrderObserver starts the normal
 *   replacement workflow.
 * - The cancel did not go through: the mark is reset without events, so a
 *   correction that keeps failing cannot restart itself.
 */
final class RearmFailedOrderCorrectionJob extends BaseQueueableJob
{
    public Position $position;

    public Order $order;

    public function __construct(int $positionId, int $orderId)
    {
        $this->position = Position::findOrFail($positionId);
        $this->order = Order::findOrFail($orderId);
    }

    public function relatable(): Position
    {
        return $this->position;
    }

    public function startOrFail(): bool
    {
        return $this->order->position_id === $this->position->id;
    }

    public function startOrSkip(): bool
    {
        return in_array($this->position->status, $this->position->activeStatuses(), true);
    }

    /**
     * @return array<string, mixed>
     */
    public function compute(): array
    {
        $result = ['position_id' => $this->position->id, 'order_id' => $this->order->id];

        if (! (OrderStatus::tryFrom((string) $this->order->status)?->requiresReplacement() ?? false)) {
            $this->order->forceFill(['reference_status' => $this->order->status])->saveQuietly();

            return $result + ['message' => 'Order was not cancelled, handled mark reset'];
        }

        $isReplaced = Order::query()
            ->where('recreated_from_order_id', $this->order->id)
            ->whereNotNull('exchange_order_id')
            ->exists();

        if ($isReplaced) {
            return $result + ['message' => 'Replacement already reached the exchange'];
        }

        $this->order->updateSaving(['reference_status' => OrderStatus::New->value]);

        return $result + ['message' => 'Handled mark removed, replacement workflow requested'];
    }
}
