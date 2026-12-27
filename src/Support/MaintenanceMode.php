<?php

declare(strict_types=1);

namespace Kraite\Core\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use StepDispatcher\Support\Steps;

/**
 * MaintenanceMode
 *
 * Lightweight, cache-backed maintenance flag for short windows where
 * the operator wants to gate cron entries off without restarting the
 * scheduler supervisor or shipping a full Laravel down() page.
 *
 * Per-prefix awareness (added 2026-05-08): the dispatcher now runs in
 * prefix-isolated pairs (default `steps_*` + `trading_steps_*`) so the
 * pause flag also speaks per prefix. Three pause scopes:
 *
 *   • `null`        — pauses BOTH dispatchers (backward compatible
 *     with the OPTIMIZE TABLE caller and any caller that wants a
 *     blanket pause). Stored under the all-scope key.
 *   • `''` (empty)  — pauses ONLY the default-prefix dispatcher.
 *   • `'trading'`   — pauses ONLY the trading-prefix dispatcher.
 *
 * `isStepsDispatchPaused($prefix)` returns true when either the
 * all-scope flag OR the per-prefix flag is set, so the all-scope
 * acts as a global override on top of any per-prefix gate.
 *
 * Storage: one Redis cache key per scope, each with its own TTL. The
 * TTL is a crash safety net — if the pause-process exits abnormally
 * before clearing the flag, dispatch auto-resumes after the TTL
 * expires instead of staying paused indefinitely. Callers should
 * still wrap pause/resume in a try/finally so the resume always runs.
 */
final class MaintenanceMode
{
    public const POST_WARMUP_RECOVERY_KEY = 'maintenance:post-warmup-recovery';

    public const POST_WARMUP_RECOVERY_SECONDS = 600;

    /**
     * Cache key gating EVERY `steps:dispatch` entry regardless of
     * prefix. Set by the no-arg / `$prefix=null` form of
     * `pauseStepsDispatch()`. The OPTIMIZE TABLE callers reach for
     * this scope so the entire dispatcher quiesces during a metadata
     * lock.
     */
    public const STEPS_DISPATCH_KEY = 'maintenance:steps-dispatch-paused';

    /**
     * Cache key prefix for per-prefix pause flags. The full key is
     * `STEPS_DISPATCH_KEY:{normalisedPrefix}` where the prefix is
     * the trailing-underscore form (`''` for default, `'trading_'`
     * for trading) so two different runtime prefixes never share
     * the same pause state.
     */
    public const STEPS_DISPATCH_PREFIX_KEY = 'maintenance:steps-dispatch-paused:prefix:';

    /**
     * Default safety-net TTL applied to every pause if the caller
     * doesn't supply one. 30 minutes is well over the worst observed
     * wall-clock for the parallel OPTIMIZE pass (~140s for the
     * largest table) yet short enough that an orphaned flag self-
     * heals on the same shift.
     */
    public const DEFAULT_TTL_SECONDS = 1800;

    /**
     * Pause every dispatcher, unless somebody paused them already. Returns a
     * token for `resumeStepsDispatchFor()`, or null when the existing pause
     * belongs to somebody else.
     */
    public static function claimStepsDispatchPause(string $reason): ?string
    {
        $token = (string) Str::uuid();

        return Cache::add(self::STEPS_DISPATCH_KEY, [
            'reason' => $reason,
            'paused_at' => now()->toIso8601String(),
            'expires_in_seconds' => self::DEFAULT_TTL_SECONDS,
            'prefix' => null,
            'token' => $token,
        ], self::DEFAULT_TTL_SECONDS) ? $token : null;
    }

    /** End the pause of this token. A pause that replaced it stays. */
    public static function resumeStepsDispatchFor(string $token): void
    {
        if ((Cache::get(self::STEPS_DISPATCH_KEY)['token'] ?? null) === $token) {
            Cache::forget(self::STEPS_DISPATCH_KEY);
        }
    }

    public static function pauseStepsDispatch(
        string $reason,
        ?int $ttlSeconds = null,
        ?string $prefix = null,
    ): void {
        Cache::put(
            self::cacheKeyFor($prefix),
            [
                'reason' => $reason,
                'paused_at' => now()->toIso8601String(),
                'expires_in_seconds' => $ttlSeconds ?? self::DEFAULT_TTL_SECONDS,
                'prefix' => $prefix,
            ],
            $ttlSeconds ?? self::DEFAULT_TTL_SECONDS,
        );
    }

    public static function resumeStepsDispatch(?string $prefix = null): void
    {
        Cache::forget(self::cacheKeyFor($prefix));
    }

    /**
     * Resume dispatch across the all-scope flag AND every known prefix.
     * Used by warmup so a prefix-specific pause (e.g. only `trading`
     * paused via `pauseStepsDispatch('trading')`) doesn't survive a
     * post-deployment warmup that called `resumeStepsDispatch(null)` —
     * which only forgets the blanket key. Mirrors the dual-prefix
     * freeze pattern used elsewhere across the codebase.
     */
    public static function resumeAllStepsDispatch(): void
    {
        Cache::forget(self::STEPS_DISPATCH_KEY);

        foreach (self::knownDispatcherPrefixes() as $prefix) {
            Cache::forget(self::cacheKeyFor($prefix));
        }
    }

    /**
     * Start the short recovery window after an ingestion deployment.
     *
     * The first balance and indicator health ticks can race the producer
     * crons immediately after warmup. During this bounded window, only the
     * dispatcher-derived freshness checks are suppressed; daemon, queue,
     * database, Redis, and mark-price health remain fully active.
     */
    public static function startPostWarmupRecovery(): void
    {
        Cache::put(
            self::POST_WARMUP_RECOVERY_KEY,
            ['started_at' => now()->toIso8601String()],
            self::POST_WARMUP_RECOVERY_SECONDS,
        );
    }

    public static function isPostWarmupRecoveryActive(): bool
    {
        return Cache::has(self::POST_WARMUP_RECOVERY_KEY);
    }

    public static function clearPostWarmupRecovery(): void
    {
        Cache::forget(self::POST_WARMUP_RECOVERY_KEY);
    }

    /**
     * Active per-prefix pause keys. Used by warmup + status surfaces
     * to enumerate every prefix the system knows about. Default and
     * `trading` are the only two prefixes the kraite codebase wires
     * — extend here if a new prefix is added.
     *
     * @return array<int, string>
     */
    public static function knownDispatcherPrefixes(): array
    {
        return ['trading'];
    }

    /**
     * Snapshot of currently-paused dispatcher scopes. Returns one entry
     * per active pause: the all-scope blanket flag AND every prefix
     * with its own flag. Used by `kraite:cooldown --status` so an
     * operator sees the full picture instead of only the all-scope
     * flag's state.
     *
     * @return array<int, array{prefix: ?string, payload: array<string, mixed>|null}>
     */
    public static function activeDispatcherPauses(): array
    {
        $entries = [];

        if (Cache::has(self::STEPS_DISPATCH_KEY)) {
            $entries[] = [
                'prefix' => null,
                'payload' => Cache::get(self::STEPS_DISPATCH_KEY),
            ];
        }

        foreach (self::knownDispatcherPrefixes() as $prefix) {
            $key = self::cacheKeyFor($prefix);
            if (Cache::has($key)) {
                $entries[] = [
                    'prefix' => $prefix,
                    'payload' => Cache::get($key),
                ];
            }
        }

        return $entries;
    }

    /**
     * Is the dispatcher paused for the given prefix?
     *
     * Returns true when EITHER the all-scope flag is set OR the
     * per-prefix flag matching `$prefix` is set. The all-scope flag
     * acts as a blanket override so an OPTIMIZE TABLE caller using
     * the no-arg `pauseStepsDispatch()` form continues to gate every
     * dispatcher entry without having to enumerate prefixes.
     */
    public static function isStepsDispatchPaused(?string $prefix = null): bool
    {
        if (Cache::has(self::STEPS_DISPATCH_KEY)) {
            return true;
        }

        if ($prefix === null) {
            return false;
        }

        return Cache::has(self::cacheKeyFor($prefix));
    }

    /**
     * Inspect the current pause record for a given scope (reason +
     * paused_at + TTL). Returns null when the requested scope is not
     * paused. The all-scope and the per-prefix scope are inspected
     * separately — pass `null` to see the all-scope record.
     *
     * @return array{reason: string, paused_at: string, expires_in_seconds: int, prefix: ?string}|null
     */
    public static function stepsDispatchPauseInfo(?string $prefix = null): ?array
    {
        $payload = Cache::get(self::cacheKeyFor($prefix));

        if (! is_array($payload)) {
            return null;
        }

        return [
            'reason' => (string) ($payload['reason'] ?? '(unknown)'),
            'paused_at' => (string) ($payload['paused_at'] ?? ''),
            'expires_in_seconds' => (int) ($payload['expires_in_seconds'] ?? self::DEFAULT_TTL_SECONDS),
            'prefix' => $payload['prefix'] ?? $prefix,
        ];
    }

    /**
     * Convenience for callers wanting a relative human-readable label
     * (e.g. "paused 23s ago"). Returns null when the requested scope
     * is not paused.
     */
    public static function stepsDispatchPausedFor(?string $prefix = null): ?CarbonInterface
    {
        $info = self::stepsDispatchPauseInfo($prefix);

        if ($info === null || $info['paused_at'] === '') {
            return null;
        }

        return now()->parse($info['paused_at']);
    }

    /**
     * Resolve the cache key for a given scope. `null` returns the
     * all-scope key; any other value normalises the prefix to its
     * trailing-underscore form (so `'trading'` and `'trading_'`
     * collapse to the same key) and appends it after the per-prefix
     * key prefix.
     */
    private static function cacheKeyFor(?string $prefix): string
    {
        if ($prefix === null) {
            return self::STEPS_DISPATCH_KEY;
        }

        return self::STEPS_DISPATCH_PREFIX_KEY.Steps::normalise($prefix);
    }
}
