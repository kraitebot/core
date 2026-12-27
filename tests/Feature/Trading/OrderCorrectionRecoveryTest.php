<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Kraite\Core\Jobs\Atomic\Order\RearmFailedOrderCorrectionJob;
use Kraite\Core\Jobs\Lifecycles\Order\PrepareOrderCorrectionJob;
use Kraite\Core\Jobs\Lifecycles\Position\PreparePositionReplacementJob;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ApiSystem;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Models\Order;
use Kraite\Core\Models\Position;
use StepDispatcher\Models\Step;
use StepDispatcher\Support\Steps;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    $system = ApiSystem::factory()->create(['canonical' => 'binance', 'name' => 'correction']);
    $account = Account::factory()->create(['api_system_id' => $system->id]);
    $symbol = ExchangeSymbol::factory()->create(['api_system_id' => $system->id]);
    $this->position = Position::factory()->long()->create(['account_id' => $account->id, 'exchange_symbol_id' => $symbol->id, 'status' => 'active']);
});

/** @param array<string, mixed> $attributes */
function correctedStop(Position $position, array $attributes = []): Order
{
    return Order::withoutEvents(fn (): Order => Order::create(array_merge([
        'position_id' => $position->id, 'uuid' => (string) Str::uuid(), 'client_order_id' => (string) Str::uuid(),
        'exchange_order_id' => (string) Str::uuid(), 'type' => 'STOP-MARKET', 'side' => 'SELL', 'position_side' => 'LONG',
        'status' => 'CANCELLED', 'reference_status' => 'CANCELLED', 'price' => '91', 'reference_price' => '90',
        'quantity' => '0', 'reference_quantity' => '0', 'is_algo' => true,
    ], $attributes)));
}

/** @return list<class-string> */
function correctionSteps(string $type = 'default'): array
{
    return Steps::usingPrefix('trading', fn (): array => Step::query()->where('type', $type)->pluck('class')->all());
}

function runCorrectionJob(string $class, Position $position, Order $order): void
{
    Steps::usingPrefix('trading', function () use ($class, $position, $order): void {
        $step = Step::create(['class' => $class, 'queue' => 'positions', 'arguments' => ['positionId' => $position->id, 'orderId' => $order->id]]);
        $job = new $class($position->id, $order->id);
        $job->step = $step;
        $job->stepPrefix = app(StepDispatcher\Support\RuntimeContext::class)->current();
        $job->handle();
    });
}

it('plans a recovery step when it cancels and recreates a moved stop-loss', function (): void {
    $order = correctedStop($this->position, ['status' => 'NEW', 'reference_status' => 'NEW']);

    runCorrectionJob(PrepareOrderCorrectionJob::class, $this->position, $order);

    expect(correctionSteps('resolve-exception'))->toBe([RearmFailedOrderCorrectionJob::class]);
});

it('starts the normal replacement when the stop-loss was cancelled and never replaced', function (bool $leftoverRow): void {
    $order = correctedStop($this->position);
    if ($leftoverRow) {
        correctedStop($this->position, ['status' => 'NEW', 'reference_status' => null, 'exchange_order_id' => null, 'recreated_from_order_id' => $order->id]);
    }

    runCorrectionJob(RearmFailedOrderCorrectionJob::class, $this->position, $order);

    expect(correctionSteps())->toContain(PreparePositionReplacementJob::class)
        ->and($order->fresh()->reference_status)->toBe('NEW');
})->with(['no new order' => false, 'new order never accepted' => true]);

it('starts nothing when protection is still there or the position is closing', function (string $case): void {
    $order = correctedStop($this->position, $case === 'cancel failed' ? ['status' => 'NEW'] : []);
    if ($case === 'replaced') {
        correctedStop($this->position, ['status' => 'NEW', 'reference_status' => 'NEW', 'recreated_from_order_id' => $order->id]);
    }
    if ($case === 'closing') {
        Position::withoutEvents(fn () => $this->position->update(['status' => 'closing']));
    }

    runCorrectionJob(RearmFailedOrderCorrectionJob::class, $this->position->fresh(), $order);

    expect(correctionSteps())->toBe([RearmFailedOrderCorrectionJob::class])
        ->and($order->fresh()->reference_status)->toBe($case === 'cancel failed' ? 'NEW' : 'CANCELLED');
})->with(['cancel failed', 'replaced', 'closing']);
