<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\NotificationLog;
use Kraite\Core\Models\Server;
use Kraite\Core\Models\Subscription;
use Kraite\Core\Models\User;
use Kraite\Core\Models\WalletTransaction;
use Kraite\Core\Support\Billing\Wallet;
use Kraite\Core\Support\NotificationService;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    config(['kraite.notifications_enabled' => true]);
    Notification::fake();
    $this->plan = Subscription::query()->updateOrCreate(['canonical' => 'renewal-test'], ['name' => 'Test', 'monthly_rate_usdt' => 75, 'trial_days' => 7, 'is_active' => true]);
    $this->customer = fn (array $attributes = []): User => User::factory()->create([
        'is_active' => true,
        'subscription_id' => $this->plan->id,
        'wallet_balance_usdt' => 200,
        'trial_started_at' => null,
        'subscription_paused_at' => null,
        'subscription_renews_at' => now()->subDay(),
        ...$attributes,
    ]);
});

it('charges one month when a payment renews the same customer during the nightly run', function (array $change): void {
    $customer = ($this->customer)();
    $raced = false;
    DB::connection()->beforeExecuting(function (string $sql) use (&$raced, $customer, $change): void {
        if (! $raced && str_contains($sql, 'for update')) {
            $raced = true;
            User::query()->whereKey($customer->id)->toBase()->update(value($change['values']));
        }
    });

    $this->artisan('kraite:cron-renew-subscriptions')->assertSuccessful();

    expect($raced)->toBeTrue()
        ->and(WalletTransaction::query()->where('user_id', $customer->id)->count())->toBe(0)
        ->and((float) $customer->fresh()->wallet_balance_usdt)->toBe(200.0);
})->with([
    'renewed meanwhile' => [['values' => fn (): array => ['subscription_renews_at' => now()->addDays(29)]]],
    'paused meanwhile' => [['values' => fn (): array => ['subscription_paused_at' => now()]]],
]);

it('still charges a due customer exactly once', function (): void {
    $customer = ($this->customer)();

    $this->artisan('kraite:cron-renew-subscriptions')->assertSuccessful();
    $this->artisan('kraite:cron-renew-subscriptions')->assertSuccessful();

    expect(WalletTransaction::query()->where('user_id', $customer->id)->count())->toBe(1)
        ->and((float) $customer->fresh()->wallet_balance_usdt)->toBe(125.0);
});

it('renews on the last day of a shorter month', function (string $from, string $to): void {
    $this->travelTo(CarbonImmutable::parse($from)->addHour());
    $customer = ($this->customer)(['subscription_renews_at' => $from]);

    (new Wallet)->runRenewal($customer);

    expect($customer->fresh()->subscription_renews_at->toDateString())->toBe($to);
})->with([
    ['2027-01-31 10:00:00', '2027-02-28'],
    ['2028-01-30 10:00:00', '2028-02-29'],
    ['2027-03-31 10:00:00', '2027-04-30'],
    ['2027-01-15 10:00:00', '2027-02-15'],
]);

it('sends nothing to customers in a test run', function (array $attributes): void {
    ($this->customer)(['wallet_balance_usdt' => 1, ...value($attributes['values'])]);

    $this->artisan('kraite:cron-renew-subscriptions --dry-run')->assertSuccessful();
    Notification::assertNothingSent();

    $this->artisan('kraite:cron-renew-subscriptions')->assertSuccessful();
    expect(Notification::sentNotifications())->not->toBeEmpty();
})->with([
    'low balance' => [['values' => fn (): array => ['subscription_renews_at' => now()->addDays(7)]]],
    'trial ends' => [['values' => fn (): array => ['trial_started_at' => now()->subDays(5), 'subscription_renews_at' => now()->addDays(2)]]],
]);

it('warns once that openings stopped, until a month is paid again', function (): void {
    $customer = ($this->customer)(['wallet_balance_usdt' => 1, 'notifications_enabled' => true, 'notification_channels' => ['mail']]);
    Kraite::query()->updateOrCreate(['id' => 1], ['email' => 'admin@example.test', 'notifications_enabled' => true]);
    Server::query()->firstOrCreate(['hostname' => gethostname()], ['ip_address' => '127.0.0.1', 'is_apiable' => false, 'needs_whitelisting' => false, 'type' => 'app']);
    config(['mail.default' => 'array']);
    Notification::swap(new ChannelManager(app()));
    NotificationService::flushNotificationCache();
    $sent = fn (): int => NotificationLog::query()->where('canonical', 'subscription_closing_mode')->where('user_id', $customer->id)->where('channel', 'mail')->count();

    $this->artisan('kraite:cron-renew-subscriptions')->assertSuccessful();
    expect($sent())->toBe(1);
    $this->travel(1)->days();
    $this->artisan('kraite:cron-renew-subscriptions')->assertSuccessful();
    expect($sent())->toBe(1);

    $customer->fresh()->forceFill(['wallet_balance_usdt' => 80])->save();
    $this->artisan('kraite:cron-renew-subscriptions')->assertSuccessful();
    $this->travel(40)->days();
    $this->artisan('kraite:cron-renew-subscriptions')->assertSuccessful();
    expect($sent())->toBe(2);
});

it('books a very small amount', function (): void {
    $customer = ($this->customer)();

    (new Wallet)->credit($customer, 0.00001, WalletTransaction::TYPE_CREDIT_TOPUP, 'Correction');
    (new Wallet)->debit($customer, 0.00001, WalletTransaction::TYPE_DEBIT_ADMIN, 'Correction');

    expect((float) $customer->fresh()->wallet_balance_usdt)->toBe(200.0)
        ->and(WalletTransaction::query()->where('user_id', $customer->id)->count())->toBe(2);
});
