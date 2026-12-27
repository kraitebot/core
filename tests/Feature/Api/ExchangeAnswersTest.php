<?php

declare(strict_types=1);

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Kraite\Core\Jobs\Models\ExchangeSymbol\DiscoverCMCTokenForExchangeSymbolJob;
use Kraite\Core\Models\ApiSystem;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Support\ApiClients\REST\BybitApiClient;
use Kraite\Core\Support\ApiClients\REST\KucoinApiClient;
use Kraite\Core\Support\NotificationMessageBuilder;
use Kraite\Core\Support\Throttlers\BybitThrottler;
use Kraite\Core\Support\Throttlers\CoinmarketCapThrottler;
use Kraite\Core\Support\Throttlers\KucoinThrottler;
use Kraite\Core\Support\ValueObjects\ApiProperties;
use Kraite\Core\Support\ValueObjects\ApiRequest;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    config(['kraite.freeze.marker_path' => sys_get_temp_dir().'/kraite-freeze-'.uniqid()]);
    Http::preventStrayRequests();
    Kraite::query()->updateOrCreate(['id' => 1], [
        'email' => 'admin@example.test',
        'binance_api_key' => 'admin-key',
        'binance_api_secret' => 'admin-secret',
        'coinmarketcap_api_key' => 'cmc-key',
    ]);
});

it('widens the time window when the server clock differs from Binance', function (): void {
    $system = ApiSystem::factory()->exchange()->create(['canonical' => 'binance', 'recvwindow_margin' => 5000]);
    Http::fake(['*' => Http::response(['serverTime' => (int) (microtime(true) * 1000) - 8000])]);

    expect(Artisan::call('kraite:update-recvwindow-safety-duration'))->toBe(0)
        ->and((int) $system->fresh()->recvwindow_margin)->toBeGreaterThanOrEqual(12000)->toBeLessThan(18000);
});

it('keeps the stored time window when Binance sends no server time', function (): void {
    $system = ApiSystem::factory()->exchange()->create(['canonical' => 'binance', 'recvwindow_margin' => 5000]);
    Http::fake(['*' => Http::response(['unexpected' => true])]);

    expect(fn () => Artisan::call('kraite:update-recvwindow-safety-duration'))->toThrow(UnexpectedValueException::class)
        ->and((int) $system->fresh()->recvwindow_margin)->toBe(5000);
});

it('sends and signs the contents of a Bybit order', function (): void {
    ApiSystem::factory()->exchange()->create(['canonical' => 'bybit', 'recvwindow_margin' => 7000]);
    Http::fake(['*' => Http::response(['retCode' => 0, 'result' => ['orderId' => '1']])]);

    (new BybitApiClient(['url' => 'https://bybit.test', 'api_key' => 'key', 'api_secret' => 'secret']))
        ->signRequest(ApiRequest::make('POST', '/v5/order/create', ApiProperties::make([
            'options' => ['category' => 'linear', 'symbol' => 'BTCUSDT', 'qty' => '0.01'],
        ])));

    Http::assertSent(function (Request $request): bool {
        $body = '{"category":"linear","symbol":"BTCUSDT","qty":"0.01"}';
        $timestamp = $request->header('X-BAPI-TIMESTAMP')[0];

        return $request->body() === $body
            && $request->header('X-BAPI-SIGN')[0] === hash_hmac('sha256', $timestamp.'key7000'.$body, 'secret');
    });
});

it('still signs the query of a Bybit read', function (): void {
    ApiSystem::factory()->exchange()->create(['canonical' => 'bybit', 'recvwindow_margin' => 7000]);
    Http::fake(['*' => Http::response(['retCode' => 0, 'result' => []])]);

    (new BybitApiClient(['url' => 'https://bybit.test', 'api_key' => 'key', 'api_secret' => 'secret']))
        ->signRequest(ApiRequest::make('GET', '/v5/order/realtime', ApiProperties::make(['options' => ['category' => 'linear']])));

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '?category=linear')
        && $request->header('X-BAPI-SIGN')[0] === hash_hmac('sha256', $request->header('X-BAPI-TIMESTAMP')[0].'key7000category=linear', 'secret'));
});

it('treats a KuCoin error inside a normal answer as an error', function (): void {
    ApiSystem::factory()->exchange()->create(['canonical' => 'kucoin']);
    Http::fake(['*' => Http::response(['code' => '400001', 'msg' => 'Invalid parameter'])]);
    $client = new KucoinApiClient(['url' => 'https://kucoin.test', 'api_key' => 'key', 'api_secret' => 'secret', 'passphrase' => 'phrase']);

    expect(fn () => $client->signRequest(ApiRequest::make('POST', '/api/v1/orders', ApiProperties::make(['options' => ['symbol' => 'XBTUSDTM']]))))
        ->toThrow(RequestException::class, 'KuCoin API error (code 400001)');
});

it('accepts a successful KuCoin answer', function (): void {
    ApiSystem::factory()->exchange()->create(['canonical' => 'kucoin']);
    Http::fake(['*' => Http::response(['code' => '200000', 'data' => ['orderId' => '9']])]);
    $client = new KucoinApiClient(['url' => 'https://kucoin.test', 'api_key' => 'key', 'api_secret' => 'secret', 'passphrase' => 'phrase']);

    $response = $client->signRequest(ApiRequest::make('POST', '/api/v1/orders', ApiProperties::make(['options' => ['symbol' => 'XBTUSDTM']])));

    expect(json_decode((string) $response->getBody(), true)['data']['orderId'])->toBe('9');
});

it('claims a request slot before the request is sent', function (string $throttler): void {
    config([
        'kraite.throttlers.coinmarketcap.requests_per_window' => 1,
        'kraite.throttlers.coinmarketcap.min_delay_between_requests_ms' => 0,
        'kraite.throttlers.bybit.requests_per_window' => 1,
        'kraite.throttlers.bybit.min_delay_ms' => 0,
        'kraite.throttlers.kucoin.requests_per_window' => 1,
        'kraite.throttlers.kucoin.min_delay_ms' => 0,
        'kraite.throttlers.kucoin.safety_threshold' => 1.0,
    ]);
    Cache::flush();

    expect($throttler::canDispatch())->toBe(0)
        ->and($throttler::canDispatch())->toBeGreaterThan(0);
})->with([CoinmarketCapThrottler::class, BybitThrottler::class, KucoinThrottler::class]);

it('names the key itself as a possible cause when an exchange refuses the server address', function (): void {
    $message = NotificationMessageBuilder::build('server_ip_not_whitelisted', ['exchange' => 'binance', 'ip_address' => '203.0.113.7']);

    expect($message['emailMessage'])->toContain('may be refusing the key itself')
        ->toContain('create a new key');
});

function unmatchedListing(): ExchangeSymbol
{
    ApiSystem::factory()->create(['canonical' => 'coinmarketcap', 'name' => 'CoinMarketCap', 'is_exchange' => false]);

    return ExchangeSymbol::factory()->create([
        'token' => 'NEWCOIN',
        'quote' => 'USDT',
        'api_system_id' => ApiSystem::factory()->exchange()->create(['canonical' => 'binance'])->id,
        'symbol_id' => null,
        'api_statuses' => ['cmc_api_called' => false, 'taapi_verified' => false, 'has_taapi_data' => false],
    ]);
}

it('asks again later when CoinMarketCap could not answer', function (int $status): void {
    $listing = unmatchedListing();
    Http::fake(['*' => Http::response(['status' => ['error_code' => 1, 'error_message' => 'temporary']], $status)]);
    Illuminate\Support\Sleep::fake();

    $result = (new DiscoverCMCTokenForExchangeSymbolJob($listing->id))->computeApiable();

    expect($result['status'])->toBe('inconclusive')
        ->and($listing->fresh()->api_statuses['cmc_api_called'])->toBeFalse();
})->with([401, 429, 503]);

it('asks only once about a ticker CoinMarketCap does not know', function (): void {
    $listing = unmatchedListing();
    Http::fake(['*' => Http::response(['status' => ['error_code' => 400, 'error_message' => 'Invalid value']], 400)]);

    $result = (new DiscoverCMCTokenForExchangeSymbolJob($listing->id))->computeApiable();

    expect($result['status'])->toBe('not_found')
        ->and($listing->fresh()->api_statuses['cmc_api_called'])->toBeTrue();
});
