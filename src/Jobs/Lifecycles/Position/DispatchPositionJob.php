<?php

declare(strict_types=1);

namespace Kraite\Core\Jobs\Lifecycles\Position;

use Kraite\Core\Abstracts\BaseQueueableJob;
use Kraite\Core\Models\Position;
use Kraite\Core\Support\Proxies\JobProxy;
use StepDispatcher\Models\Step;

/**
 * DispatchPositionJob (Orchestrator)
 *
 * Orchestrator job that creates step(s) for dispatching a position to the exchange.
 * This is the base implementation - exchange-specific overrides define the actual steps.
 *
 * Typical flow (exchange-specific):
 * • Step 1: Verify trading pair not already open (showstopper)
 * • Step 2: Set margin mode (isolated/cross)
 * • Step 3: Set leverage
 * • Step 4: Place entry order
 *
 * Exchange overrides: Jobs/Lifecycles/Position/{Exchange}/DispatchPositionJob.php
 */
class DispatchPositionJob extends BaseQueueableJob
{
    public Position $position;

    public function __construct(int $positionId)
    {
        $this->position = Position::findOrFail($positionId);
    }

    public function relatable()
    {
        return $this->position;
    }

    /**
     * Guard: Stop if position is not ready to be dispatched.
     * Requires: direction, exchange_symbol_id, and status = 'new'.
     */
    public function startOrStop(): bool
    {
        $position = $this->position->fresh();

        return $position !== null
            && filled($position->direction)
            && filled($position->exchange_symbol_id)
            && $position->status === 'new'
            && $position->account->isReadyToTrade();
    }

    public function compute()
    {
        // Base implementation - exchange-specific overrides will define the actual steps
        // This should never be called directly since all exchanges have their own implementation
        throw new \RuntimeException(
            'DispatchPositionJob must be overridden by exchange-specific implementation. '
            .'Exchange: '.$this->position->account->apiSystem->canonical
        );
    }

    /**
     * Queue the given lifecycles in order, each after the previous one, plus
     * the step that cancels the position when any of them fails.
     *
     * Atomic + idempotent chain build — a retried orchestrator must not
     * append duplicate children to a half-built or already-built block
     * (a duplicated chain here means a second market entry).
     *
     * @param  list<class-string>  $lifecycles
     * @return array{position_id: int, message: string}
     */
    protected function openThrough(array $lifecycles): array
    {
        $resolver = JobProxy::with($this->position->account);

        $built = $this->buildChildChainOnce(function (string $blockUuid) use ($resolver, $lifecycles): void {
            $nextIndex = 1;

            foreach ($lifecycles as $lifecycle) {
                $lifecycleClass = $resolver->resolve($lifecycle);
                $nextIndex = (new $lifecycleClass($this->position))->dispatch(
                    blockUuid: $blockUuid,
                    startIndex: $nextIndex,
                    workflowId: null
                );
            }

            // resolve-exception: Cancel position if any step fails
            // Note: index=1 allows immediate dispatch when promoted to Pending
            Step::create([
                'class' => $resolver->resolve(CancelPositionJob::class),
                'queue' => 'positions',
                'block_uuid' => $blockUuid,
                'index' => 1,
                'type' => 'resolve-exception',
                'arguments' => [
                    'positionId' => $this->position->id,
                    'message' => 'Position opening failed during dispatch workflow',
                ],
            ]);
        });

        return [
            'position_id' => $this->position->id,
            'message' => $built ? 'Position dispatching initiated' : 'Retry detected — child block already populated, no-op.',
        ];
    }
}
