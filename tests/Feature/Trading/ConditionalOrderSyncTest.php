<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ApiSystem;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Models\Order;
use Kraite\Core\Models\Position;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    $this->freezeTime();
    resetKraiteTestEnvironment();
});

it('keeps the stored status when the exchange does not find a conditional order', function (string $canonical, array $answer): void {
    config(['kraite.freeze.marker_path' => storage_path('framework/testing/sync-'.$canonical)]);
    $system = ApiSystem::factory()->create(['canonical' => $canonical, 'name' => $canonical.'-sync']);
    $account = Account::factory()->create(['name' => $canonical.'-sync', 'api_system_id' => $system->id, $canonical.'_api_key' => 'test', $canonical.'_api_secret' => 'test', $canonical.'_passphrase' => 'test']);
    $symbol = ExchangeSymbol::factory()->create(['token' => 'SYNC', 'quote' => 'USDT', 'asset' => 'SYNCUSDT', 'api_system_id' => $system->id]);
    $position = Position::factory()->long()->create(['account_id' => $account->id, 'exchange_symbol_id' => $symbol->id, 'status' => 'active']);
    $order = Order::createForPosition(['position_id' => $position->id, 'type' => 'STOP-MARKET', 'side' => 'SELL', 'status' => 'NEW', 'quantity' => '10', 'price' => '90', 'exchange_order_id' => 'gone', 'is_algo' => true]);
    Http::fake(['*' => Http::response($answer)]);

    $response = $order->apiSync();

    expect($response->result['status'])->toBe('NOT_FOUND')
        ->and($order->fresh()->status)->toBe('NEW');
})->with([
    'bitget' => ['bitget', ['code' => '00000', 'msg' => 'success', 'data' => ['entrustedList' => []]]],
    'kucoin' => ['kucoin', ['code' => '200000', 'data' => null]],
]);
