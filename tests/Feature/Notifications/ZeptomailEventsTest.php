<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Kraite\Core\Models\NotificationLog;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    config(['kraite.api.webhooks.zeptomail_secret' => 'zepto-test']);
    $this->log = NotificationLog::create(['canonical' => 'test', 'channel' => 'mail', 'recipient' => 'user@example.com', 'message_id' => 'req-1', 'status' => 'delivered', 'sent_at' => now()]);
});

function zeptoEvent(string $type, string $time = '2026-12-01T10:00:00Z', ?string $timestamp = null): TestResponse
{
    $body = (string) json_encode(['event_name' => [$type], 'event_message' => [['request_id' => 'req-1', 'event_data' => [['details' => [['time' => $time]]]]]]]);
    $signature = urlencode(base64_encode(hash_hmac('sha256', $body, 'zepto-test', true)));

    return test()->call('POST', '/api/webhooks/zeptomail/events', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_PRODUCER_SIGNATURE' => 'ts='.($timestamp ?? (string) (now()->getTimestamp() * 1000)).';s='.$signature], $body);
}

it('records a click after an open of the same message', function (): void {
    zeptoEvent('email_open')->assertOk();
    zeptoEvent('email_link_click')->assertOk()->assertJsonMissing(['deduped' => true]);
    zeptoEvent('email_open')->assertOk()->assertJson(['deduped' => true]);

    expect($this->log->fresh()->opened_at)->not->toBeNull()
        ->and($this->log->fresh()->gateway_response)->toHaveKeys(['open_event', 'click_event']);
});

it('accepts an event again when its first processing failed', function (): void {
    zeptoEvent('email_open', 'not a time')->assertJson(['status' => 'error']);
    zeptoEvent('email_open')->assertJson(['status' => 'success'])->assertJsonMissing(['deduped' => true]);

    expect($this->log->fresh()->opened_at)->not->toBeNull();
});

it('refuses a signature without a readable time', function (): void {
    zeptoEvent('email_open', timestamp: 'never')->assertStatus(401);
});
