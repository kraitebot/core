<?php

declare(strict_types=1);

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Kraite\Core\Abstracts\BaseExceptionHandler;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-26 22:14:37.000', 'UTC')->setTimezone('Europe/Zurich'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** @param array<string, string> $headers */
function rateLimitRefusal(int $status, array $body, array $headers = []): RequestException
{
    return new RequestException(
        'refused',
        new Request('GET', 'https://provider.test/path'),
        new Response($status, $headers, json_encode($body, JSON_THROW_ON_ERROR)),
    );
}

function secondsUntilRetry(string $system, RequestException $exception): float
{
    return now()->diffInMilliseconds(BaseExceptionHandler::make($system)->rateLimitUntil($exception), false) / 1000;
}

it('waits for the CoinMarketCap quota that ran out', function (int $code, float $from, float $to): void {
    $wait = secondsUntilRetry('coinmarketcap', rateLimitRefusal(429, ['status' => ['error_code' => $code, 'error_message' => 'limit']]));

    expect($wait)->toBeGreaterThanOrEqual($from)->toBeLessThanOrEqual($to);
})->with([
    'minute quota' => [1008, 23.0, 24.0],
    'address quota' => [1011, 23.0, 24.0],
    'daily quota' => [1009, 6323.0, 6330.0],
    'monthly quota' => [1010, 438323.0, 438330.0],
]);

it('keeps the Retry-After answer ahead of the provider rules', function (string $system): void {
    $wait = secondsUntilRetry($system, rateLimitRefusal(429, ['status' => ['error_code' => 1010]], ['Retry-After' => '90']));

    expect($wait)->toBeGreaterThanOrEqual(92.0)->toBeLessThanOrEqual(96.0);
})->with(['coinmarketcap', 'binance', 'taapi']);

it('waits for the shortest Binance window named in the answer', function (array $headers, float $expected): void {
    $wait = secondsUntilRetry('binance', rateLimitRefusal(429, ['code' => -1015, 'msg' => 'Too many orders'], $headers));

    expect($wait)->toBeGreaterThanOrEqual($expected)->toBeLessThanOrEqual($expected + 1);
})->with([
    'ten second order window' => [['X-MBX-ORDER-COUNT-10S' => '300', 'X-MBX-ORDER-COUNT-1M' => '900'], 3.0],
    'one minute weight window' => [['X-MBX-USED-WEIGHT-1M' => '2400'], 23.0],
    'no window named' => [[], 23.0],
]);

it('measures the wait on the clock of the provider', function (): void {
    $wait = secondsUntilRetry('coinmarketcap', rateLimitRefusal(
        429,
        ['status' => ['error_code' => 1009]],
        ['Date' => 'Sat, 26 Dec 2026 23:59:00 GMT'],
    ));

    expect($wait)->toBeGreaterThanOrEqual(60.0)->toBeLessThanOrEqual(67.0);
});

it('returns the moment in the local time zone, as it is stored', function (string $system, array $headers): void {
    $until = BaseExceptionHandler::make($system)->rateLimitUntil(rateLimitRefusal(429, ['code' => 1], $headers));

    expect($until->getTimezone()->getName())->toBe('Europe/Zurich')
        ->and($until->isFuture())->toBeTrue();
})->with([
    'dated Retry-After' => ['binance', ['Retry-After' => 'Sat, 26 Dec 2026 22:20:00 GMT']],
    'Bybit reset header' => ['bybit', ['X-Bapi-Limit-Reset-Timestamp' => '1798323600000']],
    'provider clock' => ['binance', ['Date' => 'Sat, 26 Dec 2026 22:14:37 GMT']],
]);

it('crosses the hour at the end of a minute window', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-26 23:59:58.000', 'UTC')->setTimezone('Europe/Zurich'));

    $wait = secondsUntilRetry('binance', rateLimitRefusal(429, ['code' => -1015], ['X-MBX-ORDER-COUNT-10S' => '300']));

    expect($wait)->toBeGreaterThanOrEqual(2.0)->toBeLessThanOrEqual(3.0);
});

it('keeps the short generic delay for a Binance clock difference', function (): void {
    $wait = secondsUntilRetry('binance', rateLimitRefusal(400, ['code' => -1021, 'msg' => 'outside of the recvWindow'], ['X-MBX-USED-WEIGHT-1M' => '3']));

    expect($wait)->toBeGreaterThanOrEqual(11.0)->toBeLessThanOrEqual(15.0);
});

it('waits three seconds when the indicator provider names no delay', function (): void {
    $wait = secondsUntilRetry('taapi', rateLimitRefusal(429, ['errors' => ['limit']]));

    expect($wait)->toBeGreaterThanOrEqual(3.0)->toBeLessThanOrEqual(3.5);
});
