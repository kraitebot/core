<?php

declare(strict_types=1);

namespace Kraite\Core\Support\Throttlers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Kraite\Core\Abstracts\BaseApiThrottler;
use Kraite\Core\Models\Kraite;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * BybitThrottler
 *
 * Rate limiter for Bybit API based on their documented limits:
 * - HTTP Level: 600 requests per 5 seconds per IP (hard limit, triggers 403 ban)
 * - API Level: Varies by endpoint and account tier (tracked via retCode 10006)
 *
 * Bybit Ban Behavior:
 * - Exceeding 600 req/5s triggers HTTP 403 "access too frequent"
 * - Ban is temporary and lifts automatically after 10 minutes
 *
 * This throttler:
 * 1. Enforces conservative rate limiting to stay under 600 req/5s
 * 2. Tracks IP ban status (403 responses)
 * 3. Enforces minimum delays between requests
 * 4. Uses sliding window to prevent bursts
 *
 * Usage:
 *   $secondsToWait = BybitThrottler::canDispatch();
 *   if ($secondsToWait > 0) {
 *       // Throttled - retry later
 *       $this->retryJob(now()->addSeconds($secondsToWait));
 *       return;
 *   }
 *   BybitThrottler::recordDispatch();
 *   // Make API request...
 *   BybitThrottler::recordResponseHeaders($response); // Optional
 */
final class BybitThrottler extends BaseApiThrottler
{
    /**
     * Pre-flight safety check called before canDispatch().
     * Checks IP ban status, minimum delay, and rate limit threshold.
     *
     * @param  int|null  $accountId  Optional account ID (not used by Bybit - all limits are IP-based)
     * @param  int|string|null  $stepId  Optional step ID for throttle logging
     * @return int Seconds to wait, or 0 if safe to proceed
     */
    /**
     * Pre-flight safety check — returns milliseconds to wait, or 0 if OK.
     * See BinanceThrottler for the ms-precision rationale.
     */
    public static function isSafeToDispatch(?int $accountId = null, int|string|null $stepId = null): int
    {
        $prefix = self::getCacheKeyPrefix();

        // 1. Minimum delay — ms precision.
        $ip = self::getCurrentIp();
        $minDelayMs = (int) config('kraite.throttlers.bybit.min_delay_ms', 0);

        if ($minDelayMs > 0) {
            try {
                $lastRequestTs = Cache::get("bybit:{$ip}:last_request");
                $lastDispatchMs = self::lastDispatchMilliseconds($prefix);

                $nowMs = self::currentTimeInMilliseconds();
                $elapsedMs = PHP_INT_MAX;

                if ($lastRequestTs) {
                    $elapsedMs = min($elapsedMs, ($nowMs / 1000 - (int) $lastRequestTs) * 1000);
                }

                if ($lastDispatchMs !== null) {
                    $elapsedMs = min($elapsedMs, max(0, $nowMs - $lastDispatchMs));
                }

                if ($elapsedMs < $minDelayMs) {
                    return $minDelayMs - (int) $elapsedMs;
                }
            } catch (Throwable $exception) {
                Log::channel('jobs')->warning('[BybitThrottler] minimum-delay cache failure — failing closed', [
                    'error' => $exception->getMessage(),
                ]);

                return 30000;
            }
        }

        // 2. IP ban (403 response) — seconds promoted to ms.
        if (self::isCurrentlyBanned()) {
            return self::getSecondsUntilBanLifts() * 1000;
        }

        try {
            $safetyThreshold = config('kraite.throttlers.bybit.safety_threshold', 0.1);
            $limitStatus = Cache::get("bybit:{$ip}:limit:status");
            $limitMax = Cache::get("bybit:{$ip}:limit:max");

            if ($limitStatus === null || $limitMax === null || $limitMax === 0) {
                return 0;
            }

            if ($limitStatus <= 0) {
                return 1000; // ~1 second in ms
            }

            $remainingPercentage = $limitStatus / $limitMax;

            if ($remainingPercentage < $safetyThreshold) {
                return 1000;
            }
        } catch (Throwable $e) {
            return 0;
        }

        return 0;
    }

    /**
     * Record Bybit response headers.
     * Bybit provides X-Bapi-Limit-Status and X-Bapi-Limit headers for rate limiting.
     *
     * @param  ResponseInterface  $response  The API response
     * @param  int|null  $accountId  Optional account ID (not used by Bybit - all limits are IP-based)
     */
    public static function recordResponseHeaders(ResponseInterface $response, ?int $accountId = null): void
    {
        try {
            $ip = self::getCurrentIp();

            // Record last request timestamp for minimum delay enforcement
            Cache::put("bybit:{$ip}:last_request", now()->timestamp, 60);

            // Parse Bybit rate limit headers
            // X-Bapi-Limit-Status: Current usage count (remaining requests)
            if ($response->hasHeader('X-Bapi-Limit-Status')) {
                $statusHeader = $response->getHeader('X-Bapi-Limit-Status');
                $status = (int) ($statusHeader[0] ?? 0);
                Cache::put("bybit:{$ip}:limit:status", $status, 60);
            }

            // X-Bapi-Limit: Maximum allowed requests
            if ($response->hasHeader('X-Bapi-Limit')) {
                $limitHeader = $response->getHeader('X-Bapi-Limit');
                $limit = (int) ($limitHeader[0] ?? 0);
                Cache::put("bybit:{$ip}:limit:max", $limit, 60);
            }
        } catch (Throwable $e) {
            // Fail silently - don't break the application if Cache fails
        }
    }

    /**
     * Check if the current server IP is currently banned by Bybit (403 response).
     */
    public static function isCurrentlyBanned(): bool
    {
        try {
            $ip = self::getCurrentIp();
            $bannedUntil = Cache::get("bybit:{$ip}:banned_until");

            return $bannedUntil && now()->timestamp < (int) $bannedUntil;
        } catch (Throwable $e) {
            // Fail CLOSED on cache failure — see BinanceThrottler for the
            // full rationale. Cache failure during distributed throttling
            // means coordination is unavailable; assume banned to prevent
            // every worker simultaneously bypassing the IP-ban gate.
            Log::channel('jobs')->warning('[BybitThrottler] isCurrentlyBanned cache failure — failing closed', [
                'error' => $e->getMessage(),
            ]);

            return true;
        }
    }

    /**
     * Record an IP ban in Cache when 403 "access too frequent" error occurs.
     * According to Bybit docs, ban lifts automatically after 10 minutes.
     *
     * @param  int  $retryAfterSeconds  Seconds until ban lifts (default: 600 = 10 minutes)
     */
    public static function recordIpBan(int $retryAfterSeconds = 600): void
    {
        try {
            $ip = self::getCurrentIp();
            $expiresAt = now()->addSeconds($retryAfterSeconds);

            Cache::put(
                "bybit:{$ip}:banned_until",
                $expiresAt->timestamp,
                $retryAfterSeconds
            );
        } catch (Throwable $e) {
            // Fail silently - failing to record ban shouldn't break the app
        }
    }

    /**
     * Bybit Rate Limits (configurable via config/kraite.php)
     *
     * Default configuration: Balanced settings to avoid 403 ban
     * - HTTP limit: 600 requests per 5 seconds
     * - We use 550/5s to stay safe (92% of limit)
     * - Uses sliding window algorithm for burst protection
     *
     * To adjust, update config/kraite.php:
     * 'throttlers.bybit.requests_per_window'
     * 'throttlers.bybit.window_seconds'
     */
    protected static function getRateLimitConfig(): array
    {
        return [
            'requests_per_window' => config('kraite.throttlers.bybit.requests_per_window', 550), // 92% of 600
            'window_seconds' => config('kraite.throttlers.bybit.window_seconds', 5),
            'min_delay_between_requests_ms' => config('kraite.throttlers.bybit.min_delay_ms', 0),
            'atomic_reservation' => true,
        ];
    }

    protected static function getCacheKeyPrefix(): string
    {
        return 'bybit_throttler';
    }

    /**
     * Get seconds until ban lifts.
     */
    protected static function getSecondsUntilBanLifts(): int
    {
        try {
            $ip = self::getCurrentIp();
            $bannedUntil = Cache::get("bybit:{$ip}:banned_until");

            if ($bannedUntil) {
                return max(0, (int) $bannedUntil - now()->timestamp);
            }

            return 0;
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Get current server IP address.
     */
    protected static function getCurrentIp(): string
    {
        return Kraite::ip();
    }
}
