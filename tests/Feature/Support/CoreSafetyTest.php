<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\SlowQuery;
use Kraite\Core\Models\User;
use Kraite\Core\Support\ValueNormalizer;

uses(Tests\TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    resetKraiteTestEnvironment();
    Kraite::query()->delete();
});

it('stores the text of a slow query exactly as it ran', function (): void {
    config(['kraite.slow_query_threshold_ms' => -1]);

    DB::select('select ? as a, ? as b, ? as c, ? as d', ['cost $12 and \\1', 'why?', null, 7]);
    config(['kraite.slow_query_threshold_ms' => 5000]);

    $stored = SlowQuery::query()->where('sql', 'like', 'select ? as a%')->sole();

    expect($stored->sql_full)->toBe("select 'cost \$12 and \\\\1' as a, 'why?' as b, NULL as c, '7' as d")
        ->and($stored->bindings)->toBe(['cost $12 and \\1', 'why?', null, 7]);
});

it('hides personal values of a slow query on the customer tables', function (string $sql): void {
    config(['kraite.slow_query_threshold_ms' => -1]);

    DB::select($sql, ['person@example.test', 42]);
    config(['kraite.slow_query_threshold_ms' => 5000]);

    $stored = SlowQuery::query()->where('sql', $sql)->sole();

    expect($stored->sql_full)->not->toContain('person@example.test')->toContain("'42'")
        ->and(json_encode($stored->bindings))->not->toContain('person@example.test');
})->with([
    'users' => ['select * from `users` where `email` = ? and `id` = ?'],
    'joined accounts' => ['select 1 from positions inner join accounts on accounts.id = positions.account_id where accounts.name = ? and accounts.id = ?'],
]);

it('returns the result of a slow query when recording it fails', function (): void {
    config(['kraite.slow_query_threshold_ms' => -1]);
    $attempts = 0;
    SlowQuery::creating(function () use (&$attempts): void {
        $attempts++;

        throw new RuntimeException('storage is full');
    });

    try {
        $rows = DB::select('select 5 as answer');
    } finally {
        config(['kraite.slow_query_threshold_ms' => 5000]);
        SlowQuery::flushEventListeners();
    }

    expect($rows[0]->answer)->toBe(5)
        ->and($attempts)->toBe(1);
});

it('resumes from the newest renewal date', function (): void {
    $this->travelTo(now()->startOfSecond());
    $user = User::factory()->create([
        'subscription_renews_at' => now()->addDays(2),
        'subscription_paused_at' => now()->subDays(3),
    ]);
    User::query()->whereKey($user->id)->update(['subscription_renews_at' => now()->addDays(32)]);

    $user->resume();

    expect($user->subscription_renews_at->equalTo(now()->addDays(35)))->toBeTrue()
        ->and($user->fresh()->subscription_renews_at->equalTo(now()->addDays(35)))->toBeTrue();
});

it('adds the paused days once when resume is asked twice', function (): void {
    $this->travelTo(now()->startOfSecond());
    $user = User::factory()->create([
        'subscription_renews_at' => now()->addDays(2),
        'subscription_paused_at' => now()->subDays(3),
    ]);
    $second = $user->fresh();

    $user->resume();
    $second->resume();

    expect($user->fresh()->subscription_renews_at->equalTo(now()->addDays(5)))->toBeTrue()
        ->and($second->isPaused())->toBeFalse();
});

it('keeps the first pause moment when pause is asked twice', function (): void {
    $this->travelTo(now()->startOfSecond());
    $user = User::factory()->create(['subscription_paused_at' => null]);
    $second = $user->fresh();
    $user->pause();
    $pausedAt = now()->copy();

    $this->travel(2)->hours();
    $second->pause();

    expect($user->fresh()->subscription_paused_at->equalTo($pausedAt))->toBeTrue();
});

it('compares immutable dates by their moment', function (): void {
    expect(ValueNormalizer::areEqual(CarbonImmutable::parse('2026-01-01 10:00', 'UTC'), CarbonImmutable::parse('2026-01-01 11:00', 'Europe/Zurich')))->toBeTrue()
        ->and(ValueNormalizer::areEqual(CarbonImmutable::parse('2026-01-01 10:00'), now()))->toBeFalse();
});
