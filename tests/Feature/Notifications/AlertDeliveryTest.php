<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Kraite\Core\Models\BinanceListenKey;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\Notification;
use Kraite\Core\Models\NotificationLog;
use Kraite\Core\Models\Server;
use Kraite\Core\Models\User;
use Kraite\Core\Notifications\Channels\AppPushChannel;
use Kraite\Core\Support\NotificationMessageBuilder;
use Kraite\Core\Support\NotificationService;
use Kraite\Core\Support\SecretMasker;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    config(['kraite.notifications_enabled' => true, 'mail.default' => 'array', 'kraite.freeze.marker_path' => storage_path('framework/testing/alert-delivery')]);
    Kraite::query()->updateOrCreate(['id' => 1], ['email' => 'admin@test.com', 'notification_channels' => ['mail'], 'notifications_enabled' => true]);
    Server::query()->firstOrCreate(['hostname' => gethostname()], ['ip_address' => '127.0.0.1', 'is_apiable' => false, 'needs_whitelisting' => false, 'type' => 'app']);
    Cache::flush();
    NotificationService::flushNotificationCache();
    Notification::query()->updateOrCreate(['canonical' => 'server_rate_limit_exceeded'], Notification::factory()->serverRateLimitExceeded()->raw(['cache_duration' => 300, 'cache_key' => ['api_system']]));
    $this->user = User::factory()->create(['is_active' => true, 'notifications_enabled' => true, 'notification_channels' => ['broken', 'working']]);
    $this->sent = new ArrayObject;
    $this->broken = new ArrayObject(['working' => false, AppPushChannel::class => false, 'broken' => true]);
    [$sent, $broken] = [$this->sent, $this->broken];
    foreach (['broken', 'working', AppPushChannel::class] as $channel) {
        app(ChannelManager::class)->extend($channel, fn () => new class($channel, $sent, $broken)
        {
            public function __construct(private string $name, private ArrayObject $sent, private ArrayObject $broken) {}

            public function send(object $notifiable, object $notification): void
            {
                if ($this->broken[$this->name]) {
                    throw new RuntimeException('provider refused');
                }
                $this->sent->append($this->name);
            }
        });
    }
});

function sendLimitedAlert(User $user): bool
{
    return NotificationService::send(user: $user, canonical: 'server_rate_limit_exceeded', referenceData: ['exchange' => 'binance'], cacheKeys: ['api_system' => 'binance']);
}

it('delivers the other channels once when the first one fails', function (): void {
    expect(sendLimitedAlert($this->user))->toBeTrue()
        ->and($this->sent->getArrayCopy())->toBe(['working', AppPushChannel::class])
        ->and(sendLimitedAlert($this->user))->toBeFalse()
        ->and($this->sent->getArrayCopy())->toHaveCount(2);
});

it('allows a new attempt when every channel failed', function (): void {
    $this->broken['working'] = $this->broken[AppPushChannel::class] = true;
    expect(sendLimitedAlert($this->user))->toBeFalse();

    $this->broken['broken'] = $this->broken['working'] = $this->broken[AppPushChannel::class] = false;
    expect(sendLimitedAlert($this->user))->toBeTrue()
        ->and($this->sent->getArrayCopy())->toBe(['broken', 'working', AppPushChannel::class]);
});

it('stores no credentials of the related record in the notification log', function (): void {
    $kraite = Kraite::query()->firstOrFail();
    $kraite->updateSaving(['nowpayments_api_key' => 'pay-value', 'nowpayments_ipn_secret' => 'ipn-value', 'resend_api_key' => 'mail-value']);

    NotificationService::send(user: $this->user, canonical: 'server_rate_limit_exceeded', referenceData: ['exchange' => 'binance'], relatable: $kraite->fresh(), duration: 0);

    $dump = (string) NotificationLog::query()->where('user_id', $this->user->id)->whereNotNull('content_dump')->value('content_dump');
    expect($dump)->toContain('"relatable"')
        ->and(str_contains($dump, 'pay-value') || str_contains($dump, 'ipn-value') || str_contains($dump, 'mail-value'))->toBeFalse()
        ->and(json_decode($dump, true)['relatable'])->toBe(['type' => Kraite::class, 'id' => $kraite->id]);
});

it('stores a password reset mail without its working link', function (): void {
    $this->user->update(['notification_channels' => ['mail']]);
    $this->user->sendPasswordResetNotification('live-reset-token-value');

    $rows = DB::table('notification_logs')->where('canonical', 'password_reset')->get();
    $mail = $rows->firstWhere('channel', 'mail');
    expect($mail)->not->toBeNull()
        ->and((string) $mail->raw_email_content)->toContain('/reset-password/[masked]')
        ->and($rows->every(fn (object $row): bool => ! str_contains($row->content_dump.$row->raw_email_content, 'live-reset-token-value')))->toBeTrue();
});

it('hides credentials when a record is turned into an array', function (string $class, array $attributes): void {
    expect((new $class)->forceFill($attributes)->toArray())->not->toHaveKeys(array_keys($attributes));
})->with([
    [Kraite::class, ['nowpayments_api_key' => 'a', 'nowpayments_ipn_secret' => 'b', 'resend_api_key' => 'c']],
    [User::class, ['pushover_key' => 'a', 'two_factor_secret' => 'b', 'two_factor_recovery_codes' => 'c']],
    [Server::class, ['secret' => 'a']],
    [BinanceListenKey::class, ['listen_key' => 'a']],
]);

it('masks only the secret part of a link', function (string $text, string $expected): void {
    expect(SecretMasker::maskUrls($text))->toBe($expected);
})->with([
    'stream key' => ['wss://fstream.binance.com/ws/'.str_repeat('aB3', 20), 'wss://fstream.binance.com/ws/[masked]'],
    'public stream' => ['wss://fstream.binance.com/ws/!markPrice@arr@1s', 'wss://fstream.binance.com/ws/!markPrice@arr@1s'],
    'json reset link' => ['"https:\/\/a.test\/reset-password\/abc?email=x"', '"https:\/\/a.test\/reset-password\/[masked]?email=x"'],
    'signed html link' => ['<a href="https://a.test/v?id=1&amp;signature=abc">', '<a href="https://a.test/v?id=1&amp;signature=[masked]">'],
    'plain text' => ['Position #12 closed.', 'Position #12 closed.'],
]);

it('can build the alert for a stream that keeps reconnecting', function (): void {
    $message = NotificationMessageBuilder::build('websocket_reconnect_storm', ['url' => 'wss://stream.test', 'attempts' => 10], null);

    expect($message['title'])->toBe('WebSocket Reconnect Storm')->and($message['emailMessage'])->toContain('10 reconnect attempts');
});
