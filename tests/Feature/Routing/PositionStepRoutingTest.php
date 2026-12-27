<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ApiSystem;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Models\ForbiddenHostname;
use Kraite\Core\Models\Order;
use Kraite\Core\Models\Position;
use Kraite\Core\Models\Server;
use Kraite\Core\Support\StepRouter;
use StepDispatcher\Models\Step;
use StepDispatcher\Support\StepDispatcher;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    config(['kraite.horizon.workers' => ['alpha' => ['positions' => []], 'beta' => ['positions' => []], 'gamma' => ['positions' => []]]]);
    foreach (['alpha' => '203.0.113.1', 'beta' => '203.0.113.2', 'gamma' => '203.0.113.3'] as $host => $ip) {
        Server::create(['hostname' => $host, 'ip_address' => $ip, 'is_apiable' => true, 'needs_whitelisting' => true, 'own_queue_name' => $host, 'type' => 'worker']);
    }
    $system = ApiSystem::factory()->create(['canonical' => 'binance', 'name' => 'routing']);
    $account = Account::factory()->create(['api_system_id' => $system->id, 'is_active' => true]);
    $symbol = ExchangeSymbol::factory()->create(['api_system_id' => $system->id]);
    $this->position = Position::factory()->long()->create(['account_id' => $account->id, 'exchange_symbol_id' => $symbol->id, 'status' => 'closing', 'total_limit_orders' => 1]);
    $this->order = Order::createForPosition(['position_id' => $this->position->id, 'type' => 'LIMIT', 'side' => 'BUY', 'status' => 'NEW', 'quantity' => '1', 'price' => '1']);
});

function routingBan(Position $position, string $ip, string $type = ForbiddenHostname::TYPE_IP_NOT_WHITELISTED): void
{
    ForbiddenHostname::create([
        'api_system_id' => $position->account->api_system_id, 'account_id' => $position->account_id, 'ip_address' => $ip,
        'type' => $type, 'forbidden_until' => $type === ForbiddenHostname::TYPE_IP_RATE_LIMITED ? now()->addMinutes(5) : null,
    ]);
}

/** @return list<string|null> */
function routedQueues(Step $step): array
{
    return array_values(array_unique(array_map(fn (): ?string => (new StepRouter)->queueForDispatch($step), range(1, 40))));
}

it('sends position and order steps only to servers the exchange accepts', function (string $kind): void {
    routingBan($this->position, '203.0.113.1');
    routingBan($this->position, '203.0.113.2');
    $step = new Step;
    $step->queue = 'positions';
    match ($kind) {
        'position argument' => $step->arguments = ['positionId' => $this->position->id],
        'order argument' => $step->arguments = ['orderId' => $this->order->id],
        'position link' => $step->forceFill(['relatable_type' => $this->position->getMorphClass(), 'relatable_id' => $this->position->id]),
        'order link' => $step->forceFill(['relatable_type' => $this->order->getMorphClass(), 'relatable_id' => $this->order->id]),
    };

    expect(routedQueues($step))->toBe(['gamma-positions']);
})->with(['position argument', 'order argument', 'position link', 'order link']);

it('still attempts position work and keeps the account on when no server is clean', function (string $type): void {
    foreach (['203.0.113.1', '203.0.113.2', '203.0.113.3'] as $ip) {
        routingBan($this->position, $ip, $type);
    }
    $step = new Step;
    $step->queue = 'positions';
    $step->arguments = ['positionId' => $this->position->id];

    expect(routedQueues($step))->each->toEndWith('-positions')
        ->and($this->position->account->fresh()->is_active)->toBeTrue();
})->with([ForbiddenHostname::TYPE_IP_NOT_WHITELISTED, ForbiddenHostname::TYPE_ACCOUNT_BLOCKED]);

it('puts account work on a queue that a server reads while every server is briefly limited', function (): void {
    foreach (['203.0.113.1', '203.0.113.2', '203.0.113.3'] as $ip) {
        routingBan($this->position, $ip, ForbiddenHostname::TYPE_IP_RATE_LIMITED);
    }
    $step = new Step;
    $step->queue = 'positions';
    $step->arguments = ['accountId' => $this->position->account_id];

    expect((StepDispatcher::getQueueResolver())($step))->toBeIn(['alpha-positions', 'beta-positions', 'gamma-positions']);
});

it('leaves an unknown queue alone', function (): void {
    $step = new Step;
    $step->queue = 'external';
    $step->arguments = ['positionId' => $this->position->id];

    expect((new StepRouter)->queueForDispatch($step))->toBeNull();
});
