<?php

declare(strict_types=1);

namespace Kraite\Core\Support;

use Carbon\Carbon;
use Exception;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use Kraite\Core\Enums\NotificationSeverity;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\Notification;
use Kraite\Core\Models\User;
use Throwable;

/**
 * NotificationMessageBuilder
 *
 * Transforms notification message canonicals into user-friendly content
 * with appropriate severity levels, action items, and exchange-specific URLs.
 *
 * IMPORTANT: This class accepts base message canonicals (e.g., 'ip_not_whitelisted')
 * without exchange prefixes. Exchange-specific context is passed via the $context array.
 * This separation allows message templates to be reusable across different API systems.
 *
 * Canonicals are validated against the notifications database table for governance.
 */
final class NotificationMessageBuilder
{
    /**
     * Build a user-friendly notification message from a base message canonical.
     *
     * @param  string|Notification  $canonical  The base message canonical or Notification model instance
     * @param  array<string, mixed>  $context  Additional context data (exchange, ip, hostname, account, amount, etc.)
     * @param  User|null  $user  The user receiving the notification (for personalization)
     * @return array{severity: NotificationSeverity, title: string, emailMessage: string, pushoverMessage: string, actionUrl: string|null, actionLabel: string|null, priority?: int}
     *
     * The optional `priority` key (int in range -2..2) is piped straight
     * through to AlertNotification's additionalParameters and overrides
     * the default severity-based mapping. Useful when a canonical wants a
     * specific Pushover priority that doesn't match the severity bucket
     * (e.g. a trading-event notification whose severity is Info but which
     * should ping the device silently with priority = -1, or a routine WAP
     * event whose High severity is delivered at normal priority = 0).
     */
    public static function build(string|Notification $canonical, array $context = [], ?AuthUser $user = null): array
    {
        // Extract canonical string from model if provided
        $canonicalString = $canonical instanceof Notification ? $canonical->canonical : $canonical;

        // Validate canonical exists in database
        // Note: canonical validation against notifications table happens during development
        // Extract common context variables with type safety
        $userName = $user !== null ? $user->name : 'there';

        // Support both Eloquent models (new format) and raw values (legacy format)
        // New format: 'apiSystem' => $model, 'apiRequestLog' => $model, 'account' => $model
        // Legacy format: 'exchange' => 'binance', 'http_code' => 418, etc.
        $apiSystem = $context['apiSystem'] ?? null;
        $apiRequestLog = $context['apiRequestLog'] ?? null;
        $accountModel = $context['account'] ?? null;
        $contextUser = $context['user'] ?? null;

        // Extract exchange info from apiSystem model or legacy 'exchange' key
        $exchangeRaw = $apiSystem ?? ($context['exchange'] ?? 'exchange');
        $exchange = is_object($exchangeRaw) ? ($exchangeRaw->canonical ?? 'exchange') : (is_string($exchangeRaw) ? $exchangeRaw : 'exchange');
        $exchangeTitle = is_object($exchangeRaw) ? ($exchangeRaw->name ?? ucfirst($exchange)) : (is_string($exchangeRaw) ? ucfirst($exchangeRaw) : ucfirst($exchange));

        // Extract IP from Engine model, explicit ip, or the canonical
        // forbidden-hostname payload field.
        $ipRaw = $context['ip'] ?? ($context['ip_address'] ?? null);
        $ip = is_string($ipRaw) ? $ipRaw : Kraite::ip();

        // Extract hostname from 'server' key (new) or 'hostname' key (legacy) or apiRequestLog
        $hostnameRaw = $context['server'] ?? ($context['hostname'] ?? ($apiRequestLog->hostname ?? gethostname()));
        $hostname = is_string($hostnameRaw) ? $hostnameRaw : (string) gethostname();

        // Build account info string from account model or legacy 'account_info' key
        $accountInfoRaw = $context['account_info'] ?? null;
        if ($accountInfoRaw === null && $accountModel && $contextUser) {
            $accountInfo = "{$contextUser->name} ({$accountModel->name})";
        } elseif ($accountInfoRaw === null && $accountModel) {
            $accountInfo = $accountModel->name;
        } else {
            $accountInfo = is_string($accountInfoRaw) ? $accountInfoRaw : null;
        }

        $accountNameRaw = $context['account_name'] ?? ($accountModel->name ?? 'your account');
        $accountName = is_string($accountNameRaw) ? $accountNameRaw : 'your account';

        $walletBalanceRaw = $context['wallet_balance'] ?? 'N/A';
        $walletBalance = is_string($walletBalanceRaw) ? $walletBalanceRaw : 'N/A';

        $unrealizedPnlRaw = $context['unrealized_pnl'] ?? 'N/A';
        $unrealizedPnl = is_string($unrealizedPnlRaw) ? $unrealizedPnlRaw : 'N/A';

        $exceptionRaw = $context['exception'] ?? null;
        $exception = is_string($exceptionRaw) ? $exceptionRaw : null;

        // Extract HTTP code from apiRequestLog model or legacy 'http_code' key
        $httpCodeRaw = $apiRequestLog->http_response_code ?? ($context['http_code'] ?? null);
        $httpCode = is_int($httpCodeRaw) ? $httpCodeRaw : (is_string($httpCodeRaw) ? (int) $httpCodeRaw : null);

        // Extract vendor code from apiRequestLog response or legacy 'vendor_code' key
        $vendorCodeRaw = $context['vendor_code'] ?? null;
        if ($vendorCodeRaw === null && $apiRequestLog) {
            $response = $apiRequestLog->response;
            if (is_array($response)) {
                $vendorCodeRaw = $response['code'] ?? $response['retCode'] ?? null;
            }
        }
        $vendorCode = is_int($vendorCodeRaw) ? $vendorCodeRaw : (is_string($vendorCodeRaw) ? (int) $vendorCodeRaw : null);

        return match ($canonicalString) {

            'server_rate_limit_exceeded' => [
                'severity' => NotificationSeverity::Info,
                'title' => 'Rate Limit Exceeded',
                'emailMessage' => "{$exchangeTitle} API rate limit exceeded.\n\n".($accountInfo ? "Account: {$accountInfo}\n" : "Type: System-level API call\n")."Server: {$hostname}\n\nPlatform automatically implemented request throttling and exponential backoff. Pending operations queued for retry.\n\nResolution steps:\n\n1. Check recent API request patterns:\n[CMD]SELECT path, COUNT(*) as requests, AVG(duration) as avg_ms FROM api_request_logs WHERE api_system_id = (SELECT id FROM api_systems WHERE canonical = '{$exchange}') AND created_at > NOW() - INTERVAL 5 MINUTE GROUP BY path ORDER BY requests DESC LIMIT 10;[/CMD]\n\n2. Check recent rate limit errors:\n[CMD]SELECT created_at, path, http_response_code, hostname FROM api_request_logs WHERE api_system_id = (SELECT id FROM api_systems WHERE canonical = '{$exchange}') AND http_response_code = 429 AND created_at > NOW() - INTERVAL 1 HOUR ORDER BY created_at DESC LIMIT 10;[/CMD]",
                'pushoverMessage' => "{$exchangeTitle} rate limit exceeded - {$hostname}".($accountInfo ? " - {$accountInfo}" : ''),
                'actionUrl' => null,
                'actionLabel' => null,
            ],

            'server_ip_forbidden' => [
                'severity' => NotificationSeverity::Critical,
                'title' => "Server IP Forbidden by Exchange — {$ip} ({$hostname})",
                'emailMessage' => "🚨 CRITICAL: Server IP forbidden by {$exchangeTitle}\n\nServer IP: [COPY]{$ip}[/COPY]\nHostname: {$hostname}\nHTTP Code: {$httpCode}\n".($vendorCode ? "Vendor Code: {$vendorCode}\n" : '')."\n".($accountInfo ? "Last request from account: {$accountInfo}\n\n" : '')."The exchange has banned our server IP. This is typically caused by:\n• Repeated rate limit violations (HTTP 418 for Binance - auto-ban 2 min to 3 days)\n• Server/IP-level restrictions (HTTP 403 with specific vendor codes)\n\nIMPACT:\n• All API requests from this server to {$exchangeTitle} are blocked\n• Jobs automatically retry on other workers if available\n• Affects all accounts using this exchange on this worker\n\nRESOLUTION:\n\nFor HTTP 418 (temporary ban):\n• System will auto-retry after ban period expires\n• Review rate limiting patterns to prevent future bans\n\nFor HTTP 403 (permanent restrictions):\n• Contact exchange support with server IP and timestamp\n• May require IP whitelisting or rotation\n\nMonitor recent API errors:\n[CMD]SELECT created_at, http_response_code, path, response FROM api_request_logs WHERE api_system_id = (SELECT id FROM api_systems WHERE canonical = '{$exchange}') AND http_response_code >= 400 ORDER BY created_at DESC LIMIT 20;[/CMD]",
                'pushoverMessage' => "🚨 {$exchangeTitle} forbidden server {$hostname} ({$ip}) - HTTP {$httpCode}",
                'actionUrl' => null,
                'actionLabel' => null,
            ],

            'server_ip_rate_limited' => (static function () use ($context, $exchangeTitle, $ip, $hostname) {
                // Extract rate limit details
                $forbiddenUntilRaw = $context['forbidden_until'] ?? null;
                $errorCode = is_string($context['error_code'] ?? null) ? $context['error_code'] : 'N/A';
                $errorMessage = is_string($context['error_message'] ?? null) ? $context['error_message'] : 'N/A';

                // Parse forbidden_until for display
                $forbiddenUntilCarbon = null;
                if (is_string($forbiddenUntilRaw)) {
                    try {
                        $forbiddenUntilCarbon = Carbon::parse($forbiddenUntilRaw);
                    } catch (Exception $e) {
                        // Invalid date format, ignore
                    }
                }

                $forbiddenText = $forbiddenUntilCarbon
                    ? "Rate limit expires: {$forbiddenUntilCarbon->format('H:i:s')} ({$forbiddenUntilCarbon->diffForHumans()})"
                    : 'Rate limit duration: Unknown (typically 2-10 minutes)';

                $pushoverRecovery = $forbiddenUntilCarbon
                    ? "Resumes: {$forbiddenUntilCarbon->format('H:i:s')}"
                    : 'Resumes: ~2-10 min';

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => "Server IP Temporarily Rate Limited — {$ip} ({$hostname})",
                    'emailMessage' => "⚠️ Server IP Temporarily Rate Limited\n\n".
                        "The server IP has been temporarily rate-limited by {$exchangeTitle}.\n\n".
                        "📊 DETAILS:\n\n".
                        "• Server IP: [COPY]{$ip}[/COPY]\n".
                        "• Hostname: {$hostname}\n".
                        "• {$forbiddenText}\n".
                        "• Error Code: {$errorCode}\n".
                        "• Error Message: {$errorMessage}\n\n".
                        "✅ AUTOMATIC RECOVERY:\n\n".
                        "• The system will automatically pause requests to {$exchangeTitle}\n".
                        "• Requests will resume after the rate limit expires\n".
                        "• No manual intervention required in most cases\n\n".
                        "🔍 IF ISSUE PERSISTS:\n\n".
                        "• Check recent API request volume:\n".
                        "[CMD]SELECT DATE_FORMAT(created_at, '%Y-%m-%d %H:%i') as minute, COUNT(*) as requests FROM api_request_logs WHERE created_at > NOW() - INTERVAL 30 MINUTE GROUP BY minute ORDER BY minute DESC;[/CMD]\n\n".
                        "• Review request patterns by endpoint:\n".
                        '[CMD]SELECT path, COUNT(*) as requests FROM api_request_logs WHERE created_at > NOW() - INTERVAL 10 MINUTE GROUP BY path ORDER BY requests DESC LIMIT 10;[/CMD]',
                    'pushoverMessage' => "{$exchangeTitle}: IP rate limited\nServer: {$hostname}\nError: {$errorCode} - {$errorMessage}\n{$pushoverRecovery}",
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'server_ip_banned' => (static function () use ($context, $exchangeTitle, $ip, $hostname) {
                // Extract ban details
                $errorCode = is_string($context['error_code'] ?? null) ? $context['error_code'] : 'N/A';
                $errorMessage = is_string($context['error_message'] ?? null) ? $context['error_message'] : 'N/A';
                $exchange = is_string($context['exchange'] ?? null) ? $context['exchange'] : 'exchange';

                return [
                    'severity' => NotificationSeverity::Critical,
                    'title' => "Server IP Permanently Banned — {$ip} ({$hostname})",
                    'emailMessage' => "🚨 CRITICAL: Server IP Permanently Banned\n\n".
                        "The server IP has been permanently banned by {$exchangeTitle}.\n\n".
                        "📊 DETAILS:\n\n".
                        "• Server IP: [COPY]{$ip}[/COPY]\n".
                        "• Hostname: {$hostname}\n".
                        "• Error Code: {$errorCode}\n".
                        "• Error Message: {$errorMessage}\n\n".
                        "⚠️ IMPACT:\n\n".
                        "• All API requests from this server to {$exchangeTitle} are BLOCKED\n".
                        "• This ban does NOT expire automatically\n".
                        "• Other workers (if available) will continue operating\n".
                        "• Manual intervention REQUIRED\n\n".
                        "🔧 RESOLUTION OPTIONS:\n\n".
                        "1. Contact {$exchangeTitle} Support:\n".
                        "   • Provide the banned IP address: {$ip}\n".
                        "   • Request IP unban or whitelist\n".
                        "   • Explain legitimate trading bot usage\n\n".
                        "2. Server IP Rotation:\n".
                        "   • Provision new server with different IP\n".
                        "   • Update infrastructure configuration\n".
                        "   • Migrate workloads to new server\n\n".
                        "3. Review Rate Limiting Patterns:\n".
                        "[CMD]SELECT DATE_FORMAT(created_at, '%Y-%m-%d %H:00') as hour, COUNT(*) as requests, SUM(CASE WHEN http_response_code = 429 THEN 1 ELSE 0 END) as rate_limits FROM api_request_logs WHERE api_system_id = (SELECT id FROM api_systems WHERE canonical = '{$exchange}') AND created_at > NOW() - INTERVAL 24 HOUR GROUP BY hour ORDER BY hour DESC;[/CMD]",
                    'pushoverMessage' => "🚨 CRITICAL: {$exchangeTitle} BANNED\nIP: {$ip}\nServer: {$hostname}\nManual intervention required!",
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'stale_priority_steps_detected' => (static function () use ($context, $hostname) {
                // Extract stale step details - CRITICAL: steps stuck even after recovery
                $count = is_int($context['count'] ?? null) ? $context['count'] : 0;
                $oldestStepId = is_int($context['oldest_step_id'] ?? null) ? $context['oldest_step_id'] : 0;
                $oldestCanonical = is_string($context['oldest_canonical'] ?? null) ? $context['oldest_canonical'] : 'N/A';
                $oldestGroup = is_string($context['oldest_group'] ?? null) ? $context['oldest_group'] : 'N/A';
                $oldestIndex = is_int($context['oldest_index'] ?? null) ? $context['oldest_index'] : 0;
                $oldestMinutesStuck = is_int($context['oldest_minutes_stuck'] ?? null) ? $context['oldest_minutes_stuck'] : 0;
                $oldestDispatchedAt = is_string($context['oldest_dispatched_at'] ?? null) ? $context['oldest_dispatched_at'] : 'N/A';

                return [
                    'severity' => NotificationSeverity::Critical,
                    'title' => 'Recovered Steps Still Stuck - Manual Action Required',
                    'emailMessage' => "🚨 CRITICAL: {$count} step(s) are stuck again after recovery!\n\n".
                        "Self-healing did not hold. These steps were requeued at high priority on their original worker lanes but are still not being processed.\n\n".
                        "Oldest stuck step:\n\n".
                        "• Step ID: {$oldestStepId}\n".
                        "• Class: {$oldestCanonical}\n".
                        "• Group: {$oldestGroup}\n".
                        "• Index: {$oldestIndex}\n".
                        "• Minutes Stuck: {$oldestMinutesStuck}\n".
                        "• Dispatched At: {$oldestDispatchedAt}\n".
                        "• Server: {$hostname}\n\n".
                        "MANUAL INTERVENTION REQUIRED:\n\n".
                        "• Check the affected queue workers: supervisorctl status\n".
                        "• Check Redis connection\n".
                        "• Check circuit breaker (can_dispatch_steps)\n".
                        '• Consider resetting steps to Pending state',
                    'pushoverMessage' => "🚨 CRITICAL: {$count} step(s) STILL stuck after recovery!\n".
                        "Self-healing FAILED\n".
                        "Oldest: Step #{$oldestStepId}\n".
                        "Stuck: {$oldestMinutesStuck}m\n".
                        'MANUAL ACTION REQUIRED',
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'stale_dispatched_steps_detected' => (static function () use ($context, $hostname) {
                // Extract stale step details
                $count = is_int($context['count'] ?? null) ? $context['count'] : 0;
                $oldestStepId = is_int($context['oldest_step_id'] ?? null) ? $context['oldest_step_id'] : 0;
                $oldestCanonical = is_string($context['oldest_canonical'] ?? null) ? $context['oldest_canonical'] : 'N/A';
                $oldestGroup = is_string($context['oldest_group'] ?? null) ? $context['oldest_group'] : 'N/A';
                $oldestIndex = is_int($context['oldest_index'] ?? null) ? $context['oldest_index'] : 0;
                $oldestMinutesStuck = is_int($context['oldest_minutes_stuck'] ?? null) ? $context['oldest_minutes_stuck'] : 0;
                $oldestDispatchedAt = is_string($context['oldest_dispatched_at'] ?? null) ? $context['oldest_dispatched_at'] : 'N/A';
                $promotedCount = is_int($context['promoted_count'] ?? null) ? $context['promoted_count'] : 0;

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => 'Stale Dispatched Steps Detected',
                    'emailMessage' => "{$count} step(s) stuck in Dispatched state for over 5 minutes.\n\n".
                        "✅ SELF-HEALING APPLIED:\n\n".
                        "{$promotedCount} step(s) raised to high priority and requeued on their original worker lanes.\n\n".
                        "Oldest stuck step:\n\n".
                        "• Step ID: {$oldestStepId}\n".
                        "• Class: {$oldestCanonical}\n".
                        "• Group: {$oldestGroup}\n".
                        "• Index: {$oldestIndex}\n".
                        "• Minutes Stuck: {$oldestMinutesStuck}\n".
                        "• Dispatched At: {$oldestDispatchedAt}\n".
                        "• Server: {$hostname}\n\n".
                        "If issue persists, check:\n\n".
                        "• Redis connection\n".
                        "• The affected queue workers (supervisorctl status)\n".
                        '• Circuit breaker (can_dispatch_steps)',
                    'pushoverMessage' => "{$count} step(s) stuck in Dispatched\n".
                        "Self-healing: {$promotedCount} requeued at high priority\n".
                        "Oldest: Step #{$oldestStepId}\n".
                        "Stuck: {$oldestMinutesStuck}m",
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'group_no_progress_detected' => (static function () use ($context, $hostname) {
                $group = is_string($context['group'] ?? null) ? $context['group'] : 'N/A';
                $pendingCount = is_int($context['pending_count'] ?? null) ? $context['pending_count'] : 0;
                $lastTerminalUpdate = is_string($context['last_terminal_update'] ?? null) ? $context['last_terminal_update'] : 'never';
                $thresholdSeconds = is_int($context['progress_threshold_seconds'] ?? null) ? $context['progress_threshold_seconds'] : 0;
                $thresholdMinutes = $thresholdSeconds > 0 ? (int) round($thresholdSeconds / 60) : 0;
                $stepsTable = is_string($context['steps_table'] ?? null) ? $context['steps_table'] : 'steps';
                $dispatcherTable = is_string($context['dispatcher_table'] ?? null) ? $context['dispatcher_table'] : 'steps_dispatcher';

                return [
                    'severity' => NotificationSeverity::Critical,
                    'title' => "Dispatcher Group '{$group}' Stalled",
                    'emailMessage' => "🚨 CRITICAL: Dispatcher group has Pending work but no terminal-state progress.\n\n".
                        "📊 DETAILS:\n\n".
                        "• Group: {$group}\n".
                        "• Pending steps: {$pendingCount}\n".
                        "• Last terminal update: {$lastTerminalUpdate}\n".
                        "• Threshold: {$thresholdMinutes} minute(s)\n".
                        "• Server: {$hostname}\n".
                        "• Table set: {$stepsTable}\n\n".
                        "⚠️ WHAT THIS MEANS:\n\n".
                        'This watchdog catches dispatcher wedges that the per-step stuck detector misses — '.
                        'no individual step is stuck, but no group-level work is concluding either. '.
                        'The 2026-04-25 incident hid this exact failure mode for 16h before manual '.
                        "intervention; this alarm closes that blind spot.\n\n".
                        "🔍 RESOLUTION STEPS:\n\n".
                        "1. Inspect the wedged group's tick state:\n".
                        "[CMD]SELECT `group`, can_dispatch, current_tick_id, updated_at FROM {$dispatcherTable} WHERE `group` = '{$group}';[/CMD]\n\n".
                        "2. Check the Pending pile-up:\n".
                        "[CMD]SELECT class, COUNT(*) c, MIN(created_at) oldest FROM {$stepsTable} WHERE `group` = '{$group}' AND state = 'StepDispatcher\\\\States\\\\Pending' GROUP BY class ORDER BY c DESC LIMIT 10;[/CMD]\n\n".
                        "3. Look for Skipped parents with non-null child_block_uuid (the historical wedge shape):\n".
                        "[CMD]SELECT id, class, child_block_uuid, updated_at FROM {$stepsTable} WHERE `group` = '{$group}' AND state = 'StepDispatcher\\\\States\\\\Skipped' AND child_block_uuid IS NOT NULL;[/CMD]\n\n".
                        "4. Compare healthy vs wedged groups' last terminal update:\n".
                        "[CMD]SELECT `group`, MAX(updated_at) last_terminal FROM {$stepsTable} WHERE state IN ('StepDispatcher\\\\States\\\\Completed','StepDispatcher\\\\States\\\\Skipped','StepDispatcher\\\\States\\\\Cancelled','StepDispatcher\\\\States\\\\Failed','StepDispatcher\\\\States\\\\Stopped') GROUP BY `group` ORDER BY last_terminal;[/CMD]",
                    'pushoverMessage' => "🚨 Group '{$group}' wedged\nPending: {$pendingCount}\nLast progress: {$lastTerminalUpdate}\nServer: {$hostname}",
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'dispatcher_group_drain_recheck' => (static function () use ($context, $hostname) {
                $group = is_string($context['group'] ?? null) ? $context['group'] : 'N/A';
                $drained = (bool) ($context['drained'] ?? false);
                $pendingNow = is_int($context['pending_now'] ?? null) ? $context['pending_now'] : 0;
                $pendingAtAlert = is_int($context['pending_at_alert'] ?? null) ? $context['pending_at_alert'] : 0;

                if ($drained) {
                    return [
                        'severity' => NotificationSeverity::Info,
                        'title' => "Dispatcher Group '{$group}' Recovered",
                        'emailMessage' => "✅ Follow-up: dispatcher group '{$group}' DRAINED on its own.\n\n".
                            "• Pending now: 0 (was {$pendingAtAlert} at the stall alert)\n".
                            "• Server: {$hostname}\n\n".
                            'The earlier CRITICAL stall self-resolved within 15 minutes — no action needed.',
                        'pushoverMessage' => "✅ Group '{$group}' drained (was {$pendingAtAlert} pending). Self-recovered, no action.",
                        'actionUrl' => null,
                        'actionLabel' => null,
                    ];
                }

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => "Dispatcher Group '{$group}' STILL Stalled",
                    'emailMessage' => "⚠️ Follow-up: dispatcher group '{$group}' is STILL stalled 15 minutes after the first alert.\n\n".
                        "• Pending now: {$pendingNow} (was {$pendingAtAlert})\n".
                        "• Server: {$hostname}\n\n".
                        'The stall did NOT self-resolve — manual intervention likely needed. Inspect the wedged group (see the original CRITICAL alert for the SQL probes).',
                    'pushoverMessage' => "⚠️ Group '{$group}' STILL stalled after 15min. Pending: {$pendingNow}. Investigate.",
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'exchange_symbol_no_taapi_data' => (static function () use ($context) {
                // Support both new format ('exchangeSymbol') and legacy format ('exchange_symbol')
                $exchangeSymbol = $context['exchangeSymbol'] ?? ($context['exchange_symbol'] ?? null);

                // Build display string manually: "TOKEN/QUOTE@Exchange" for readability
                $displayString = 'Exchange Symbol';
                if ($exchangeSymbol) {
                    $symbolToken = $exchangeSymbol->token ?? 'UNKNOWN';
                    $quoteCanonical = $exchangeSymbol->quote ?? 'UNKNOWN';
                    $exchangeName = $exchangeSymbol->apiSystem->name ?? 'UNKNOWN';
                    $displayString = "{$symbolToken}/{$quoteCanonical}@{$exchangeName}";
                }

                return [
                    'severity' => NotificationSeverity::Info,
                    'title' => $displayString.' Auto-Deactivated',
                    'emailMessage' => "ℹ️ Exchange Symbol Auto-Deactivated\n\n".
                        'Exchange Symbol: '.$displayString."\n".
                        "Reason: Consistent lack of TAAPI indicator data\n".
                        'Failed Requests: '.($context['failure_count'] ?? 'N/A')." in last 24 hours\n\n".
                        "📊 WHAT HAPPENED:\n\n".
                        'This exchange symbol has been automatically deactivated because TAAPI (Technical Analysis API) consistently failed to provide indicator data. '.
                        "After multiple consecutive failures, the platform determined this symbol is not supported by TAAPI and deactivated it to prevent further errors.\n\n".
                        "✅ IMPACT:\n\n".
                        "• Symbol marked as auto_disabled = true\n".
                        "• Symbol marked with auto_disabled_reason = 'no_indicator_data'\n".
                        "• Symbol marked as receives_indicator_data = false\n".
                        "• No more TAAPI requests will be made for this symbol\n".
                        "• No new positions will be opened for this symbol\n".
                        '• Already open positions will continue normally',
                    'pushoverMessage' => 'Exchange Symbol: '.$displayString."\n".
                        'Reason: '.($context['failure_count'] ?? 'N/A')." Taapi failures\n".
                        'Action: Changed to Deactivated and Ineligible',
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'token_delisting' => (static function () use ($context, $exchangeTitle) {
                // Extract delisting details
                $pairText = is_string($context['pair_text'] ?? null) ? $context['pair_text'] : 'N/A';
                $deliveryDate = is_string($context['delivery_date'] ?? null) ? $context['delivery_date'] : 'N/A';
                $positionsCount = is_int($context['positions_count'] ?? null) ? $context['positions_count'] : 0;
                $positionsDetails = is_string($context['positions_details'] ?? null) ? $context['positions_details'] : '';

                $message = "🚨 Token Delisting Detected\n\n".
                    "Exchange: {$exchangeTitle}\n".
                    "Token: {$pairText}\n".
                    "Deadline: {$deliveryDate} UTC\n".
                    "Total open positions: {$positionsCount}\n\n";

                if ($positionsCount > 0) {
                    $message .= "⚠️ OPEN POSITIONS - System will not take any action on them:\n\n{$positionsDetails}";
                }

                $pushoverMessage = "Exchange: {$exchangeTitle}\n".
                    "Token: {$pairText}\n".
                    "Deadline: {$deliveryDate}\n".
                    "Total open positions: {$positionsCount}";

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => 'Token Delisting Detected',
                    'emailMessage' => $message,
                    'pushoverMessage' => $pushoverMessage,
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'slow_query_detected' => (static function () use ($context) {
                $sqlFull = is_string($context['sql_full'] ?? null) ? $context['sql_full'] : 'N/A';
                $timeMs = is_int($context['time_ms'] ?? null) ? $context['time_ms'] : 0;
                $connection = is_string($context['connection'] ?? null) ? $context['connection'] : 'unknown';
                $thresholdMs = is_int($context['threshold_ms'] ?? null) ? $context['threshold_ms'] : 2500;

                // Truncate SQL for pushover (max ~256 chars recommended)
                $truncatedSql = mb_strlen($sqlFull) > 100 ? mb_substr($sqlFull, 0, length: 100).'...' : $sqlFull;

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => 'Slow Database Query Detected',
                    'emailMessage' => "A database query exceeded the configured threshold.\n\n".
                        "Query duration: {$timeMs}ms\n".
                        "Threshold: {$thresholdMs}ms\n".
                        "Connection: {$connection}\n\n".
                        "Query:\n\n".
                        "[CMD]{$sqlFull}[/CMD]",
                    'pushoverMessage' => "Query duration: {$timeMs}ms\n".
                        "Threshold: {$thresholdMs}ms\n".
                        "Query: {$truncatedSql}",
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'exchange_symbol_price_misaligned' => (static function () use ($context) {
                $symbol = is_string($context['symbol'] ?? null) ? $context['symbol'] : 'unknown';
                $exchangeName = is_string($context['exchange'] ?? null) ? $context['exchange'] : 'unknown';
                $live = $context['live_price'] ?? null;
                $binance = $context['binance_price'] ?? null;
                $ratio = $context['ratio'] ?? null;
                $liveStr = is_numeric($live) ? mb_rtrim(mb_rtrim(number_format((float) $live, 12, '.', ''), '0'), '.') : 'n/a';
                $binanceStr = is_numeric($binance) ? mb_rtrim(mb_rtrim(number_format((float) $binance, 12, '.', ''), '0'), '.') : 'n/a';
                $ratioStr = is_numeric($ratio) ? (string) $ratio : 'n/a';

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => "Price mismatch — {$symbol} on {$exchangeName} disabled",
                    'emailMessage' => "{$symbol} on {$exchangeName} was switched off because its live price diverged from the active Binance same-asset reference. This may indicate a different contract unit, a token rebrand, or genuine venue price divergence.\n\n".
                        "Live price: {$liveStr}\n".
                        "Binance reference: {$binanceStr}\n".
                        "Ratio (live / Binance): {$ratioStr}\n\n".
                        'It is now is_price_aligned=false, so it is excluded from trading without changing the sysadmin-owned manual flag. Review the symbol mapping and both venue contracts before clearing the alignment issue.',
                    'pushoverMessage' => "Price mismatch {$symbol} ({$exchangeName}) — ratio {$ratioStr}, symbol disabled",
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'server_ip_not_whitelisted' => (static function () use ($exchangeTitle, $ip, $accountName) {
                return [
                    'severity' => NotificationSeverity::High,
                    'title' => "Please Whitelist Our Server IP — {$ip}",
                    'emailMessage' => "Hi!\n\n".
                        "We noticed that your {$exchangeTitle} API key requires IP whitelisting. ".
                        "To ensure uninterrupted service, please add our server IP to your API key whitelist.\n\n".
                        "Exchange: {$exchangeTitle}\n".
                        "Account: {$accountName}\n".
                        "IP to whitelist: [COPY]{$ip}[/COPY]\n\n".
                        "🔧 HOW TO ADD:\n\n".
                        "1. Log into {$exchangeTitle}\n".
                        "2. Go to API Management\n".
                        "3. Edit the API key used for \"{$accountName}\"\n".
                        "4. Add this IP to the whitelist: {$ip}\n".
                        "5. Save\n\n".
                        "If this IP is already on the whitelist, {$exchangeTitle} may be refusing the key itself. ".
                        "Check that the key still exists, is enabled and has futures trading permission, or create a new key.\n\n".
                        'Once done, everything will work seamlessly. Thank you!',
                    'pushoverMessage' => "{$exchangeTitle}: Please whitelist IP {$ip}\nAccount: {$accountName}",
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'account_all_workers_blacklisted' => (static function () use ($exchangeTitle, $accountName) {
                return [
                    'severity' => NotificationSeverity::Critical,
                    'title' => '🚨 URGENT — Account Deactivated, Portfolio Unmanaged',
                    'emailMessage' => "🚨 ACCOUNT DEACTIVATED — YOUR PORTFOLIO IS UNMANAGED\n\n".
                        "Every Kraite worker server IP is currently blacklisted on {$exchangeTitle} for your account \"{$accountName}\".\n\n".
                        "The system cannot communicate with the exchange at all to manage your open positions, so the account has been disabled to stop further failed dispatches.\n\n".
                        "⚠️ YOUR OPEN POSITIONS REMAIN ON THE EXCHANGE BUT ARE NOT BEING MANAGED.\n".
                        "No new orders will be placed. No take-profits will be re-calculated. No stop-losses will be re-adjusted. Until you intervene, the strategy is frozen and the positions are exposed to market moves with no automated response.\n\n".
                        "🔧 HOW TO RECOVER:\n\n".
                        "1. Log into {$exchangeTitle} and verify your API key is valid and has the correct permissions (Futures trading, IP whitelisting).\n".
                        "2. Add EVERY Kraite worker IP to your API key whitelist (see the IP list in your account settings).\n".
                        "3. Once the whitelist is fixed, re-activate the account in the admin panel.\n".
                        "4. The first cron tick after re-activation will verify connectivity end-to-end and resume management.\n\n".
                        '⏱️ Until you complete these steps, the account stays disabled and the system will not touch your positions.',
                    'pushoverMessage' => "🚨 {$exchangeTitle} ACCOUNT DEACTIVATED\n".
                        "Account: {$accountName}\n".
                        "Every worker IP is blacklisted — positions are unmanaged.\n".
                        'Fix API key + whitelist + re-activate now.',
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'server_account_blocked' => (static function () use ($context, $exchangeTitle, $ip, $hostname, $accountName) {
                // Extract details
                $errorCode = is_string($context['error_code'] ?? null) ? $context['error_code'] : 'N/A';
                $errorMessage = is_string($context['error_message'] ?? null) ? $context['error_message'] : 'N/A';
                $accountId = $context['account_id'] ?? null;

                return [
                    'severity' => NotificationSeverity::Critical,
                    'title' => 'Account API Access Blocked',
                    'emailMessage' => "🚨 Account API Access Blocked\n\n".
                        "Your {$exchangeTitle} account API access has been blocked.\n\n".
                        "📊 DETAILS:\n\n".
                        "• Account: {$accountName}\n".
                        "• Server IP: {$ip}\n".
                        "• Hostname: {$hostname}\n".
                        "• Error Code: {$errorCode}\n".
                        "• Error Message: {$errorMessage}\n\n".
                        "⚠️ POSSIBLE CAUSES:\n\n".
                        "• API key has been revoked or disabled\n".
                        "• API key permissions are insufficient\n".
                        "• Account has been restricted by the exchange\n".
                        "• Payment or subscription issues\n\n".
                        "🔧 HOW TO FIX:\n\n".
                        "1. Log into your {$exchangeTitle} account\n".
                        "2. Go to API Management settings\n".
                        "3. Check your API key status\n".
                        "4. If needed, generate a new API key with correct permissions:\n".
                        "   • Enable Futures trading (if using futures)\n".
                        "   • Enable Spot trading (if using spot)\n".
                        "   • Enable Read permissions\n".
                        "5. Update your API credentials in the platform\n\n".
                        "⏱️ WHAT HAPPENS NEXT:\n\n".
                        "• Once you fix the API key, update your credentials in Settings\n".
                        '• The system will automatically resume operations',
                    'pushoverMessage' => "🚨 {$exchangeTitle} API BLOCKED\nAccount: {$accountName}\nCheck API key permissions",
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            // Trading-lifecycle notifications. Context keys:
            //   token        — e.g. "GMX"
            //   pair         — e.g. "GMXUSDT"
            //   direction    — "LONG" or "SHORT"
            //   position_id  — DB id (optional but useful in the body)
            //   account_name — e.g. "Main Binance Account"
            // Priority override per canonical: most are -1 (low / silent),
            // the WAP event is 1 (high / bypass quiet hours).
            'position_opened' => (static function () use ($context) {
                $token = is_string($context['token'] ?? null) ? $context['token'] : 'symbol';
                $pair = is_string($context['pair'] ?? null) ? $context['pair'] : $token;
                $direction = is_string($context['direction'] ?? null) ? $context['direction'] : '';
                $positionId = is_int($context['position_id'] ?? null) ? (int) $context['position_id'] : null;
                $accountName = is_string($context['account_name'] ?? null) ? $context['account_name'] : 'account';
                $entry = is_string($context['entry_price'] ?? null) ? $context['entry_price'] : null;
                $qty = is_string($context['quantity'] ?? null) ? $context['quantity'] : null;

                $posRef = $positionId !== null ? "#{$positionId}" : '';

                $pushoverLines = ["📈 {$direction} {$pair} opened · {$posRef}"];
                if ($entry !== null && $qty !== null) {
                    $pushoverLines[] = "Entry: {$entry} × {$qty}";
                } elseif ($entry !== null) {
                    $pushoverLines[] = "Entry: {$entry}";
                } elseif ($qty !== null) {
                    $pushoverLines[] = "Quantity: {$qty}";
                }
                $pushoverLines[] = "Account: {$accountName}";

                $emailLines = [
                    "📈 Position {$posRef} opened",
                    '',
                    "• Pair: {$pair}",
                    "• Direction: {$direction}",
                    "• Account: {$accountName}",
                ];
                if ($entry !== null) {
                    $emailLines[] = "• Entry price: {$entry}";
                }
                if ($qty !== null) {
                    $emailLines[] = "• Quantity: {$qty}";
                }
                $emailLines[] = '';
                $emailLines[] = 'Market entry filled; TP / SL / LIMITs placed.';

                return [
                    'severity' => NotificationSeverity::Info,
                    'priority' => -1,
                    'title' => "Position Opened — {$direction} {$pair}",
                    'emailMessage' => implode(separator: "\n", array: $emailLines),
                    'pushoverMessage' => implode(separator: "\n", array: $pushoverLines),
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'position_closed' => (static function () use ($context) {
                $token = is_string($context['token'] ?? null) ? $context['token'] : 'symbol';
                $pair = is_string($context['pair'] ?? null) ? $context['pair'] : $token;
                $direction = is_string($context['direction'] ?? null) ? $context['direction'] : '';
                $positionId = is_int($context['position_id'] ?? null) ? (int) $context['position_id'] : null;
                $accountName = is_string($context['account_name'] ?? null) ? $context['account_name'] : 'account';
                $closingPrice = is_string($context['closing_price'] ?? null) ? $context['closing_price'] : null;
                $filledLimits = is_int($context['filled_limits'] ?? null) ? (int) $context['filled_limits'] : null;
                $wasFastTraded = ! empty($context['was_fast_traded']);
                $manuallyClosed = ! empty($context['manually_closed']);

                $posRef = $positionId !== null ? "#{$positionId}" : '';
                $fastLabel = $wasFastTraded ? ' · fast trade' : '';
                $closeVerb = $manuallyClosed ? 'manually closed' : 'closed';

                $pushoverLines = ["🏁 {$direction} {$pair} {$closeVerb} · {$posRef}{$fastLabel}"];
                if ($manuallyClosed) {
                    $pushoverLines[] = 'Closed outside Kraite.';
                }
                if ($closingPrice !== null) {
                    $pushoverLines[] = "Exit: {$closingPrice}";
                }
                if ($filledLimits !== null) {
                    $pushoverLines[] = "DCA rungs filled: {$filledLimits}";
                }
                $pushoverLines[] = "Account: {$accountName}";

                $emailLines = [
                    "🏁 Position {$posRef} {$closeVerb}".($wasFastTraded ? ' (fast trade)' : ''),
                    '',
                    "• Pair: {$pair}",
                    "• Direction: {$direction}",
                    "• Account: {$accountName}",
                ];
                if ($manuallyClosed) {
                    $emailLines[] = '• Close origin: outside Kraite';
                }
                if ($closingPrice !== null) {
                    $emailLines[] = "• Closing price: {$closingPrice}";
                }
                if ($filledLimits !== null) {
                    $emailLines[] = "• DCA rungs filled: {$filledLimits}";
                }

                return [
                    'severity' => NotificationSeverity::Info,
                    'priority' => -1,
                    'title' => ($manuallyClosed ? 'Position Manually Closed' : 'Position Closed')." — {$direction} {$pair}",
                    'emailMessage' => implode(separator: "\n", array: $emailLines),
                    'pushoverMessage' => implode(separator: "\n", array: $pushoverLines),
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'position_penultimate_limit_filled' => (static function () use ($context) {
                $token = is_string($context['token'] ?? null) ? $context['token'] : 'symbol';
                $pair = is_string($context['pair'] ?? null) ? $context['pair'] : $token;
                $direction = is_string($context['direction'] ?? null) ? $context['direction'] : '';
                $positionId = is_int($context['position_id'] ?? null) ? (int) $context['position_id'] : null;
                $filledLimits = is_int($context['filled_limits'] ?? null) ? (int) $context['filled_limits'] : 0;
                $totalLimits = is_int($context['total_limits'] ?? null) ? (int) $context['total_limits'] : 0;
                $oldTp = is_string($context['old_tp_price'] ?? null) ? $context['old_tp_price'] : null;
                $newTp = is_string($context['new_tp_price'] ?? null) ? $context['new_tp_price'] : null;
                $oldQty = is_string($context['old_tp_quantity'] ?? null) ? $context['old_tp_quantity'] : null;
                $newQty = is_string($context['new_tp_quantity'] ?? null) ? $context['new_tp_quantity'] : null;
                $breakEven = is_string($context['break_even_price'] ?? null) ? $context['break_even_price'] : null;

                $posRef = $positionId !== null ? "#{$positionId}" : '';

                $pushoverLines = ["🧮 Penultimate DCA filled · {$direction} {$pair} · {$posRef}"];
                $pushoverLines[] = "DCA rungs filled: {$filledLimits}/{$totalLimits}";
                if ($oldTp !== null && $newTp !== null) {
                    $pushoverLines[] = "TP price: {$oldTp} → {$newTp}";
                } elseif ($newTp !== null) {
                    $pushoverLines[] = "TP price: {$newTp}";
                }
                if ($oldQty !== null && $newQty !== null) {
                    $pushoverLines[] = "TP qty: {$oldQty} → {$newQty}";
                } elseif ($newQty !== null) {
                    $pushoverLines[] = "TP qty: {$newQty}";
                }
                if ($breakEven !== null) {
                    $pushoverLines[] = "Break-even: {$breakEven}";
                }

                $emailLines = [
                    "🧮 Penultimate DCA limit filled on position {$posRef}",
                    '',
                    "• Pair: {$pair}",
                    "• Direction: {$direction}",
                    "• DCA rungs filled: {$filledLimits}/{$totalLimits}",
                ];
                if ($breakEven !== null) {
                    $emailLines[] = "• Break-even (exchange): {$breakEven}";
                }
                if ($oldTp !== null && $newTp !== null) {
                    $emailLines[] = "• TP price: {$oldTp} → {$newTp}";
                }
                if ($oldQty !== null && $newQty !== null) {
                    $emailLines[] = "• TP quantity: {$oldQty} → {$newQty}";
                }
                $emailLines[] = '';
                $emailLines[] = "The penultimate DCA rung filled; TP was repositioned against the exchange's breakEvenPrice.";

                return [
                    'severity' => NotificationSeverity::High,
                    'priority' => 0,
                    'title' => "Penultimate Limit Filled — {$direction} {$pair}",
                    'emailMessage' => implode(separator: "\n", array: $emailLines),
                    'pushoverMessage' => implode(separator: "\n", array: $pushoverLines),
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'position_high_profit_closed' => (static function () use ($context) {
                $token = is_string($context['token'] ?? null) ? $context['token'] : 'symbol';
                $pair = is_string($context['pair'] ?? null) ? $context['pair'] : $token;
                $direction = is_string($context['direction'] ?? null) ? $context['direction'] : '';
                $positionId = is_int($context['position_id'] ?? null) ? (int) $context['position_id'] : null;
                $filledLimits = is_int($context['filled_limits'] ?? null) ? (int) $context['filled_limits'] : 0;
                $closingPrice = is_string($context['closing_price'] ?? null) ? $context['closing_price'] : null;
                $manuallyClosed = ! empty($context['manually_closed']);

                $posRef = $positionId !== null ? "#{$positionId}" : '';

                $pushoverLines = ["🎉 Nice one! · {$direction} {$pair} · {$posRef}"];
                if ($manuallyClosed) {
                    $pushoverLines[] = 'Position manually closed outside Kraite.';
                }
                if ($closingPrice !== null) {
                    $pushoverLines[] = "Exit: {$closingPrice}";
                }
                $pushoverLines[] = "DCA rungs filled: {$filledLimits}";

                $emailLines = [
                    "🎉 High-profit position {$posRef} ".($manuallyClosed ? 'manually closed' : 'closed'),
                    '',
                    "• Pair: {$pair}",
                    "• Direction: {$direction}",
                    "• DCA rungs filled: {$filledLimits}",
                ];
                if ($manuallyClosed) {
                    $emailLines[] = '• Close origin: outside Kraite';
                }
                if ($closingPrice !== null) {
                    $emailLines[] = "• Closing price: {$closingPrice}";
                }
                $emailLines[] = '';
                $emailLines[] = 'The strategy ran the ladder down/up before reversing. Nice.';

                return [
                    'severity' => NotificationSeverity::Info,
                    'priority' => -1,
                    'title' => ($manuallyClosed ? '🎉 High-Profit Position Manually Closed' : '🎉 High-Profit Close')." — {$direction} {$pair}",
                    'emailMessage' => implode(separator: "\n", array: $emailLines),
                    'pushoverMessage' => implode(separator: "\n", array: $pushoverLines),
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'position_pump_cooldown_triggered' => (static function () use ($context) {
                $token = is_string($context['token'] ?? null) ? $context['token'] : 'symbol';
                $pair = is_string($context['pair'] ?? null) ? $context['pair'] : $token;
                $changePercent = is_string($context['change_percent'] ?? null) ? $context['change_percent'] : 'N/A';
                $threshold = is_string($context['threshold'] ?? null) ? $context['threshold'] : 'N/A';
                $tradeableAt = is_string($context['tradeable_at'] ?? null) ? $context['tradeable_at'] : 'soon';
                $currentPrice = is_string($context['current_price'] ?? null) ? $context['current_price'] : null;
                $dailyClose = is_string($context['daily_close'] ?? null) ? $context['daily_close'] : null;

                $pushoverLines = [
                    "⚠️ Pump cooldown · {$pair}",
                    "Move: {$changePercent}% (threshold {$threshold}%)",
                ];
                if ($currentPrice !== null && $dailyClose !== null) {
                    $pushoverLines[] = "Price: {$currentPrice} vs daily {$dailyClose}";
                }
                $pushoverLines[] = "Tradeable again: {$tradeableAt}";

                $emailLines = [
                    "⚠️ Pump cooldown triggered for {$pair}",
                    '',
                    "• Price change: {$changePercent}% (threshold {$threshold}%)",
                ];
                if ($currentPrice !== null && $dailyClose !== null) {
                    $emailLines[] = "• Current vs daily close: {$currentPrice} vs {$dailyClose}";
                }
                $emailLines[] = "• Tradeable again: {$tradeableAt}";
                $emailLines[] = '';
                $emailLines[] = 'Symbol auto-disabled from new-position selection until the cooldown expires. Review whether this was a news-driven move (leave cooled) or noise (manually re-enable).';

                return [
                    'severity' => NotificationSeverity::High,
                    'priority' => 1,
                    'title' => "Pump Cooldown — {$pair}",
                    'emailMessage' => implode(separator: "\n", array: $emailLines),
                    'pushoverMessage' => implode(separator: "\n", array: $pushoverLines),
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'position_opening_failed' => (static function () use ($context) {
                $token = is_string($context['token'] ?? null) ? $context['token'] : 'symbol';
                $pair = is_string($context['pair'] ?? null) ? $context['pair'] : $token;
                $direction = is_string($context['direction'] ?? null) ? $context['direction'] : '';
                $positionId = is_int($context['position_id'] ?? null) ? (int) $context['position_id'] : null;
                $reason = is_string($context['reason'] ?? null) ? $context['reason'] : 'Unknown error';
                $tokenBlocked = (bool) ($context['token_blocked'] ?? false);

                $posRef = $positionId !== null ? "#{$positionId}" : '';

                $pushoverLines = [
                    "⛔ Opening failed · {$direction} {$pair} · {$posRef}",
                    "Reason: {$reason}",
                ];
                if ($tokenBlocked) {
                    $pushoverLines[] = "Token {$token} auto-disabled from selection.";
                }

                $emailLines = [
                    "⛔ Position opening failed {$posRef} on {$pair}",
                    '',
                    "• Direction: {$direction}",
                    "• Reason: {$reason}",
                ];
                if ($tokenBlocked) {
                    $emailLines[] = "• Token {$token} system-blocked so the scheduler won't retry it; the sysadmin-owned manual flag was not changed.";
                }
                $emailLines[] = '';
                $emailLines[] = 'Inspect the position on the exchange UI, reconcile if needed, and re-enable the token manually once the root cause is addressed.';

                return [
                    'severity' => NotificationSeverity::High,
                    'priority' => 1,
                    'title' => "Opening Failed — {$pair}",
                    'emailMessage' => implode(separator: "\n", array: $emailLines),
                    'pushoverMessage' => implode(separator: "\n", array: $pushoverLines),
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'position_residual_detected' => (static function () use ($context) {
                $token = is_string($context['token'] ?? null) ? $context['token'] : 'symbol';
                $pair = is_string($context['pair'] ?? null) ? $context['pair'] : $token;
                $direction = is_string($context['direction'] ?? null) ? $context['direction'] : '';
                $positionId = is_int($context['position_id'] ?? null) ? (int) $context['position_id'] : null;
                $residual = is_string($context['residual_amount'] ?? null) ? $context['residual_amount'] : 'N/A';

                $posRef = $positionId !== null ? "#{$positionId}" : '';

                $pushoverLines = [
                    "🚨 Residual position · {$direction} {$pair} · {$posRef}",
                    "Amount on exchange: {$residual}",
                    'Reconcile manually on the exchange.',
                ];

                $emailLines = [
                    "🚨 Residual position {$posRef} on {$pair}",
                    '',
                    "• Direction: {$direction}",
                    "• Residual amount: {$residual}",
                    '',
                    'Close-on-exchange reported success but the exchange still carries a position. Possible causes:',
                    '• Partial fill race',
                    '• reduceOnly rejection',
                    '• Exchange-side ledger lag',
                    '',
                    'Inspect on the exchange UI and reconcile manually.',
                ];

                return [
                    'severity' => NotificationSeverity::Critical,
                    // Critical → default mapping (priority 2 emergency) is
                    // correct here — this is a genuine wake-up-now event.
                    'title' => "Residual Position — {$pair}",
                    'emailMessage' => implode(separator: "\n", array: $emailLines),
                    'pushoverMessage' => implode(separator: "\n", array: $pushoverLines),
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'market_regime_critical' => (function () use ($context) {
                $score = (int) ($context['score'] ?? 0);
                $hours = (int) ($context['cooldown_hours'] ?? 24);
                $hostname = is_string($context['hostname'] ?? null) ? $context['hostname'] : (string) gethostname();

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => "BSCS Critical — {$score}/100, opens paused {$hours}h",
                    'emailMessage' => "Black Swan Composite Score crossed the cooldown threshold (score={$score}).\n\n".
                        "New position opens paused for {$hours} hours via the system cooldown gate. ".
                        "Existing positions untouched (no auto-close, no SL move).\n\n".
                        "If the score is still high when the cooldown expires, another {$hours}h window arms automatically. ".
                        "If recovered, the gate releases and you'll receive a `market_regime_recovered` notification.\n\n".
                        "Server: {$hostname}",
                    'pushoverMessage' => "BSCS Critical {$score}/100 — opens paused for {$hours}h",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 1,
                ];
            })(),

            'market_regime_score_changed' => (function () use ($context) {
                $previousScoreValue = $context['previous_score'] ?? 0;
                $scoreValue = $context['score'] ?? 0;
                $transitionValue = $context['transition'] ?? '';
                $previousScore = is_numeric($previousScoreValue)
                    ? max(0, min(100, (int) $previousScoreValue))
                    : 0;
                $score = is_numeric($scoreValue)
                    ? max(0, min(100, (int) $scoreValue))
                    : 0;
                $transition = is_string($transitionValue) ? $transitionValue : '';

                return match ($transition) {
                    'activated' => [
                        'severity' => NotificationSeverity::Info,
                        'title' => "BSCS active — {$score}/100",
                        'emailMessage' => "Black Swan Composite Score moved from 0 to {$score}/100. One or more warning signals are now active. This score change alone does not mean new position openings are paused; a separate breaker notification confirms any trading pause.",
                        'pushoverMessage' => "BSCS moved 0 → {$score}/100 — warning signals active",
                        'actionUrl' => null,
                        'actionLabel' => null,
                    ],
                    'maximum' => [
                        'severity' => NotificationSeverity::High,
                        'title' => 'BSCS maximum — 100/100',
                        'emailMessage' => 'Black Swan Composite Score reached 100/100. All five warning signals are active. Trading-pause state is reported separately by the BSCS breaker notification.',
                        'pushoverMessage' => 'BSCS reached 100/100 — all warning signals active',
                        'actionUrl' => null,
                        'actionLabel' => null,
                    ],
                    'cleared' => [
                        'severity' => NotificationSeverity::Info,
                        'title' => 'BSCS cleared — 0/100',
                        'emailMessage' => "Black Swan Composite Score returned from {$previousScore}/100 to 0. All BSCS warning signals are clear. An active trading cooldown is not released early; a separate recovery notification confirms when new openings resume.",
                        'pushoverMessage' => "BSCS returned {$previousScore} → 0/100 — warning signals clear",
                        'actionUrl' => null,
                        'actionLabel' => null,
                    ],
                    default => throw new InvalidArgumentException("Unknown BSCS score transition: {$transition}"),
                };
            })(),

            'market_regime_recovered' => (function () use ($context) {
                $score = (int) ($context['score'] ?? 0);

                return [
                    'severity' => NotificationSeverity::Info,
                    'title' => "BSCS Recovered — {$score}/100, opens resumed",
                    'emailMessage' => "Black Swan Composite Score has fallen below the cooldown threshold (score={$score}). ".
                        'The system cooldown has been released; new position opens resume on the next `kraite:cron-create-positions` tick.',
                    'pushoverMessage' => "BSCS recovered to {$score}/100 — opens resumed",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => -1,
                ];
            })(),

            'market_shock_circuit_breaker' => (function () use ($context) {
                $rules = (string) ($context['rules'] ?? 'unknown');
                $formatMetric = static function (mixed $value, bool $percentage = false): string {
                    if (! is_numeric($value)) {
                        return 'unavailable';
                    }

                    return (string) (float) $value.($percentage ? '%' : '');
                };
                $btc15m = $formatMetric($context['btc_15m_pct'] ?? null, true);
                $btc1h = $formatMetric($context['btc_1h_pct'] ?? null, true);
                $altBasket = $formatMetric($context['alt_basket_1h_pct'] ?? null, true);
                $corr = $formatMetric($context['corr_1h'] ?? null);
                $hours = (int) ($context['cooldown_hours'] ?? 24);
                $hostname = is_string($context['hostname'] ?? null) ? $context['hostname'] : (string) gethostname();

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => "Market shock detected — opens paused {$hours}h",
                    'emailMessage' => "MarketShockCircuitBreaker fired ({$rules}).\n\n".
                        "BTC 15m: {$btc15m}   BTC 1h: {$btc1h}   Alt basket 1h: {$altBasket}   Corr 1h: {$corr}\n\n".
                        "New position opens paused for {$hours} hours via the shared BSCS cooldown gate. ".
                        "Existing positions untouched.\n\n".
                        'Detector cadence is 1 minute on 15m klines for BTC + 4 alts; this is faster than the hourly BSCS compute would have noticed. '.
                        "Cooldown will release automatically; if cascade keeps firing, the next detector run is silent (no spam).\n\n".
                        "Server: {$hostname}",
                    'pushoverMessage' => "Market shock ({$rules}) — opens paused {$hours}h. BTC 15m {$btc15m} / 1h {$btc1h}",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 1,
                ];
            })(),

            'market_shock_recovered' => (function () use ($context) {
                $score = (int) ($context['score'] ?? 0);

                return [
                    'severity' => NotificationSeverity::Info,
                    'title' => 'Market shock cleared — opens resumed',
                    'emailMessage' => "The fast market-shock cooldown expired with BSCS at {$score}/100. New position openings have resumed; existing positions were never interrupted.",
                    'pushoverMessage' => "Market shock cleared — opens resumed (BSCS {$score}/100)",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => -1,
                ];
            })(),

            'trading_guard_paused' => (function () use ($context) {
                $reason = (string) ($context['reason'] ?? 'system protection');
                $evidence = (string) ($context['evidence'] ?? '');

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => 'Trading guard — opens paused',
                    'emailMessage' => "The trading health guard paused new position openings.\n\nTrigger: {$reason}\nEvidence: {$evidence}\n\nExisting positions remain protected and continue trading.",
                    'pushoverMessage' => "Trading guard paused opens — {$reason}. {$evidence}",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 1,
                ];
            })(),

            'trading_guard_recovered' => (function () use ($context) {
                $reason = (string) ($context['reason'] ?? 'system protection cleared');
                $evidence = (string) ($context['evidence'] ?? '');

                return [
                    'severity' => NotificationSeverity::Info,
                    'title' => 'Trading guard recovered — opens resumed',
                    'emailMessage' => "The trading health guard stayed clean for its recovery window and resumed new position openings.\n\nCleared: {$reason}\nEvidence: {$evidence}",
                    'pushoverMessage' => "Trading guard recovered — opens resumed. {$reason}. {$evidence}",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => -1,
                ];
            })(),

            'websocket_reconnect_storm' => (static function () use ($context) {
                $url = is_string($context['url'] ?? null) ? $context['url'] : 'wss://(unknown)';
                $attempts = (int) ($context['attempts'] ?? 0);

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => 'WebSocket Reconnect Storm',
                    'emailMessage' => "A live exchange stream failed to recover after {$attempts} reconnect attempts in a row. The bot keeps trying.\n\nURL: {$url}\nAttempts without data: {$attempts}\n\nInvestigate upstream (URL deprecation, IP ban, network or DNS outage).",
                    'pushoverMessage' => "WS reconnect storm — {$attempts} attempts without data.",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 0,
                ];
            })(),

            'websocket_reconnect_triggered' => (static function () use ($context) {
                $url = is_string($context['url'] ?? null) ? $context['url'] : 'wss://(unknown)';
                $idleSeconds = (int) ($context['idle_seconds'] ?? 0);
                $framesReceived = (int) ($context['frames_received'] ?? 0);
                $uptime = (int) ($context['uptime_seconds'] ?? 0);

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => 'WebSocket Idle-Timeout Reconnect',
                    'emailMessage' => "The price-stream WebSocket received no frames for {$idleSeconds}s and is forcing a reconnect.\n\nURL: {$url}\nFrames received this connection: {$framesReceived}\nUptime before reconnect: {$uptime}s\n\nIf this fires repeatedly without the data healing, investigate upstream (URL deprecation, IP ban, upstream outage).",
                    'pushoverMessage' => "WS reconnect — idle {$idleSeconds}s, frames={$framesReceived} (uptime {$uptime}s).",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 0,
                ];
            })(),

            'price_data_stale' => (static function () use ($context) {
                $count = (int) ($context['stale_count'] ?? 0);
                $oldest = (int) ($context['oldest_age_seconds'] ?? 0);
                $sample = is_array($context['sample_pairs'] ?? null)
                    ? implode(', ', array_slice($context['sample_pairs'], 0, 5))
                    : '';

                return [
                    'severity' => NotificationSeverity::Critical,
                    'title' => 'Mark Price Data Stale',
                    'emailMessage' => "{$count} enabled exchange_symbols have not received a mark_price update in over 60 seconds.\n\nOldest age: {$oldest}s\nSample: {$sample}\n\nThe WebSocket reconnect loop is not healing the underlying problem. Likely causes: URL deprecation by Binance, IP ban, upstream gateway outage. Trading guards continue using stale prices for selection — investigate immediately.",
                    'pushoverMessage' => "Mark prices stale ({$count} symbols, oldest {$oldest}s) — investigate.",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 1,
                ];
            })(),

            'market_regime_compute_stale' => (function () use ($context) {
                $hours = (int) ($context['stale_hours'] ?? 0);

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => 'BSCS Compute Stale',
                    'emailMessage' => "Black Swan Composite Score has not been recomputed for {$hours} hours. The hourly cron `kraite:cron-compute-market-regime` may be failing. The gate (Phase 2) fail-opens on stale signals — opens still allowed.\n\nInvestigate Horizon and check for repeated failures of `ComputeMarketRegimeJob`.",
                    'pushoverMessage' => "BSCS compute stale {$hours}h — investigate",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 1,
                ];
            })(),

            'subscription_low_balance' => (static function () use ($context) {
                $renewsAt = is_string($context['renews_at'] ?? null) ? $context['renews_at'] : null;
                $balance = (float) ($context['balance_usdt'] ?? 0);
                $rate = (float) ($context['monthly_rate_usdt'] ?? 0);
                $shortfall = (float) ($context['shortfall_usdt'] ?? 0);

                $renewsLabel = $renewsAt ?? 'soon';

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => 'Renewal in 7 days — wallet short',
                    'emailMessage' => "Your Kraite subscription renews on {$renewsLabel} at the current monthly rate of {$rate} USDT.\n\n".
                        "Current balance: {$balance} USDT — short {$shortfall} USDT for the next renewal.\n\n".
                        'Top up before the renewal date to avoid the bot pausing new positions. Existing positions will continue to TP/SL regardless.',
                    'pushoverMessage' => "Kraite renews {$renewsLabel} — wallet {$balance} USDT, short {$shortfall}. Top up to avoid pause.",
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'subscription_closing_mode' => (static function () use ($context) {
                $rate = (float) ($context['monthly_rate_usdt'] ?? 0);
                $balance = (float) ($context['balance_usdt'] ?? 0);
                $shortfall = (float) ($context['shortfall_usdt'] ?? 0);

                return [
                    'severity' => NotificationSeverity::Critical,
                    'title' => 'Renewal failed — read-only mode',
                    'emailMessage' => "Your Kraite wallet ({$balance} USDT) cannot cover the monthly renewal rate ({$rate} USDT). You need {$shortfall} USDT more.\n\n".
                        "The bot is now in read-only mode for your accounts:\n".
                        "  • New positions are blocked.\n".
                        "  • Existing positions continue trading their full lifecycle to TP/SL — they are not closed early.\n\n".
                        'Top up your wallet to resume new opens. The renewal will retry the moment the balance covers the monthly rate.',
                    'pushoverMessage' => 'Kraite renewal failed — read-only mode. New opens paused, existing trades unaffected. Top up to resume.',
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 1,
                ];
            })(),

            'subscription_trial_ending' => (static function () use ($context) {
                $rate = (float) ($context['monthly_rate_usdt'] ?? 0);
                $shortfall = (float) ($context['shortfall_usdt'] ?? 0);
                $balance = (float) ($context['balance_usdt'] ?? 0);

                return [
                    'severity' => NotificationSeverity::Info,
                    'title' => 'Trial ends in 2 days — wallet short',
                    'emailMessage' => "Your free Kraite trial ends in 2 days.\n\n".
                        "After the trial, the bot debits the monthly subscription rate of {$rate} USDT once per renewal cycle. Your current wallet balance is {$balance} USDT — {$shortfall} USDT short of the first renewal.\n\n".
                        'Top up before the trial ends to keep the bot running without interruption. If your wallet is short at the first renewal tick, your accounts go into read-only mode (existing positions continue, no new opens) until you top up.',
                    'pushoverMessage' => "Kraite trial ends in 2 days — wallet {$balance} USDT, short {$shortfall}. Top up to keep trading.",
                    'actionUrl' => null,
                    'actionLabel' => null,
                ];
            })(),

            'subscription_topup_confirmed' => (static function () use ($context, $user) {
                $amount = (float) ($context['amount_usdt'] ?? 0);
                $balance = (float) ($context['balance_after'] ?? 0);
                $source = is_string($context['source'] ?? null) ? $context['source'] : 'top-up';
                $rate = (float) ($context['monthly_rate_usdt'] ?? 0);
                $shortfall = (float) ($context['shortfall_usdt'] ?? 0);
                $renewalRan = (bool) ($context['renewal_ran'] ?? false);
                $payCurrency = is_string($context['pay_currency'] ?? null) ? $context['pay_currency'] : null;
                $sufficient = $shortfall <= 0;

                $statusLine = match (true) {
                    $renewalRan => 'Renewal applied immediately — accounts back in write-mode.',
                    $sufficient => 'Balance now covers the next renewal.',
                    default => "Still {$shortfall} USDT short of the next renewal.",
                };

                // One-click "fund the rest" link in the email when the wallet
                // is still short. Uses the same coin the user just paid in so
                // they don't repick. Signed URL valid for 7 days.
                $actionUrl = null;
                $actionLabel = null;
                if (! $sufficient && $shortfall > 0 && $payCurrency !== null && $user instanceof User) {
                    try {
                        $actionUrl = URL::temporarySignedRoute(
                            'billing.quick-topup',
                            now()->addDays(7),
                            [
                                'user' => $user->id,
                                'amount' => round($shortfall, 4),
                                'coin' => $payCurrency,
                            ],
                        );
                        $actionLabel = sprintf(
                            'Top up the remaining %s USDT in %s',
                            number_format($shortfall, 2),
                            mb_strtoupper($payCurrency),
                        );
                    } catch (Throwable) {
                        // Route not registered or signing failed — fall back
                        // to no CTA. The body still tells the user to top up
                        // from /billing manually.
                    }
                }

                return [
                    'severity' => NotificationSeverity::Info,
                    'title' => "Top-up credited: {$amount} USDT",
                    'emailMessage' => "Your Kraite wallet has been credited.\n\n".
                        "Source: {$source}\n".
                        "Amount: {$amount} USDT\n".
                        "New balance: {$balance} USDT\n".
                        "Monthly rate: {$rate} USDT\n\n".
                        $statusLine.
                        ($actionUrl !== null
                            ? "\n\nYou can top up the remaining amount with one click — the link below pre-fills the shortfall and the same coin you just paid with."
                            : ''),
                    'pushoverMessage' => "Kraite +{$amount} USDT → balance {$balance} USDT. {$statusLine}",
                    'actionUrl' => $actionUrl,
                    'actionLabel' => $actionLabel,
                ];
            })(),

            // Proactive 5-minute drift spotter — fires when an active position
            // disagrees with the exchange after the 10-minute quiet window.
            // The reactive cron (kraite:cron-sync-orders) is the primary
            // healer; this notification means the spotter found something
            // the reactive loop missed for ≥10 minutes and dispatched a
            // sync-orders pass to recover.
            'position_wap_self_healed' => (static function () use ($context) {
                $pair = is_string($context['pair'] ?? null) ? $context['pair'] : 'unknown';
                $direction = is_string($context['direction'] ?? null) ? $context['direction'] : '?';
                $accountName = is_string($context['account_name'] ?? null) ? $context['account_name'] : 'account';
                $exchange = is_string($context['exchange'] ?? null) ? $context['exchange'] : 'exchange';
                $positionId = isset($context['position_id']) ? (int) $context['position_id'] : null;
                $tpQty = is_string($context['tp_quantity'] ?? null) ? $context['tp_quantity'] : '?';
                $expectedQty = is_string($context['expected_quantity'] ?? null) ? $context['expected_quantity'] : '?';

                $posRef = $positionId !== null ? "#{$positionId}" : '';

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => 'WAP Self-Heal Dispatched',
                    'emailMessage' => "🩹 Stuck WAP detected on position {$posRef} {$pair} {$direction}.\n\n".
                        "Account: {$accountName} ({$exchange})\n".
                        "Take-profit covers: {$tpQty}\n".
                        "Filled entry ladder totals: {$expectedQty}\n\n".
                        'A DCA fill landed on the exchange but the take-profit resize never committed — the position was under-covered. '.
                        "The drift spotter has dispatched `ApplyWapJob` to recompute the WAP and resize the TP from a fresh exchange snapshot.\n\n".
                        "If this notification keeps re-firing every 5 minutes, the heal itself is failing — inspect:\n".
                        "[CMD]SELECT id, class, state, error_message FROM trading_steps WHERE JSON_EXTRACT(arguments, '$.positionId') = {$positionId} ORDER BY id DESC LIMIT 10;[/CMD]",
                    'pushoverMessage' => "🩹 WAP heal: {$pair} {$direction} ({$accountName}) — TP covers {$tpQty}, fills total {$expectedQty}; re-applying WAP",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 1,
                ];
            })(),

            // Exchange contract rename, auto-processed (TON → GRAM shape):
            // the old listing was retired with the one-way `renamed` block,
            // the successor recorded its ancestry and entered the standard
            // evaluation funnel. Open positions on the retired listing are
            // reported here and left for a human decision.
            'exchange_symbol_renamed' => (static function () use ($context) {
                $oldToken = is_string($context['old_token'] ?? null) ? $context['old_token'] : '?';
                $newToken = is_string($context['new_token'] ?? null) ? $context['new_token'] : '?';
                $quote = is_string($context['quote'] ?? null) ? $context['quote'] : '?';
                $exchange = is_string($context['exchange'] ?? null) ? $context['exchange'] : 'exchange';
                $coinName = is_string($context['coin_name'] ?? null) ? $context['coin_name'] : 'unknown coin';
                $openPositions = isset($context['open_positions']) ? (int) $context['open_positions'] : 0;
                $retiredId = isset($context['retired_exchange_symbol_id']) ? (int) $context['retired_exchange_symbol_id'] : null;
                $successorId = isset($context['successor_exchange_symbol_id']) ? (int) $context['successor_exchange_symbol_id'] : null;

                $positionsLine = $openPositions > 0
                    ? "⚠ {$openPositions} OPEN position(s) still reference the retired listing. The exchange now reports them under {$newToken}{$quote} — review and handle manually; nothing was auto-migrated."
                    : 'No open positions reference the retired listing.';

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => 'Exchange Symbol Renamed',
                    'emailMessage' => "{$coinName}: {$oldToken}{$quote} was renamed to {$newToken}{$quote} on {$exchange}.\n\n".
                        "The old listing (#{$retiredId}) was retired — blocked with reason `renamed`, keeping its full candle history archived and out of every pipeline. ".
                        "The new listing (#{$successorId}) recorded its ancestry and now re-earns tradability through the normal backtesting funnel; expect it to sit rejected until enough {$newToken} data accumulates.\n\n".
                        "{$positionsLine}\n\n".
                        "Inspect:\n[CMD]SELECT id, token, quote, system_disabled_reason, renamed_from_exchange_symbol_id FROM exchange_symbols WHERE id IN ({$retiredId}, {$successorId});[/CMD]",
                    'pushoverMessage' => "Renamed: {$oldToken}→{$newToken} ({$exchange})".($openPositions > 0 ? " — {$openPositions} OPEN position(s) need review" : ' — no open positions'),
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => $openPositions > 0 ? 1 : 0,
                ];
            })(),

            // Rename-shaped match outside the recency window: same coin
            // identity, same exchange and quote, but the old listing
            // vanished too long ago to auto-link. Nothing was blocked or
            // threaded — the admin decides.
            'exchange_symbol_rename_suspected' => (static function () use ($context) {
                $oldToken = is_string($context['old_token'] ?? null) ? $context['old_token'] : '?';
                $newToken = is_string($context['new_token'] ?? null) ? $context['new_token'] : '?';
                $quote = is_string($context['quote'] ?? null) ? $context['quote'] : '?';
                $exchange = is_string($context['exchange'] ?? null) ? $context['exchange'] : 'exchange';
                $coinName = is_string($context['coin_name'] ?? null) ? $context['coin_name'] : 'unknown coin';
                $retiredId = isset($context['retired_exchange_symbol_id']) ? (int) $context['retired_exchange_symbol_id'] : null;
                $successorId = isset($context['successor_exchange_symbol_id']) ? (int) $context['successor_exchange_symbol_id'] : null;

                return [
                    'severity' => NotificationSeverity::Medium,
                    'title' => 'Possible Exchange Symbol Rename',
                    'emailMessage' => "{$coinName}: new listing {$newToken}{$quote} on {$exchange} resolves to the same coin as the delisted {$oldToken}{$quote} (#{$retiredId}) — but that listing vanished outside the detection window, so this could equally be a real delisting plus a later relisting or a contract migration.\n\n".
                        "Nothing was auto-processed. If this IS a rename, retire the old listing manually (system block `renamed`) and set renamed_from_exchange_symbol_id = {$retiredId} on the new listing (#{$successorId}).",
                    'pushoverMessage' => "Possible rename: {$oldToken}→{$newToken} ({$exchange}) — NOT auto-processed, review needed",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 0,
                ];
            })(),

            'position_exchange_only_detected' => (static function () use ($context) {
                $pair = is_string($context['pair'] ?? null) ? $context['pair'] : 'unknown';
                $direction = is_string($context['direction'] ?? null) ? $context['direction'] : '?';
                $accountName = is_string($context['account_name'] ?? null) ? $context['account_name'] : 'account';
                $exchange = is_string($context['exchange'] ?? null) ? $context['exchange'] : 'exchange';
                $exchangeData = is_array($context['exchange_data'] ?? null) ? $context['exchange_data'] : [];
                $quantity = (string) ($exchangeData['quantity'] ?? $exchangeData['positionAmt'] ?? $exchangeData['size'] ?? '?');

                return [
                    'severity' => NotificationSeverity::Critical,
                    'title' => 'Untracked Exchange Position Detected',
                    'emailMessage' => "The exchange reports an open position that Kraite does not currently track.\n\n".
                        "Account: {$accountName} ({$exchange})\n".
                        "Position: {$pair} {$direction}\n".
                        "Quantity: {$quantity}\n\n".
                        'No automatic order or position change was made. Verify the exchange position and recover or close it deliberately.',
                    'pushoverMessage' => "CRITICAL: untracked {$pair} {$direction} position on {$accountName}",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 1,
                ];
            })(),

            'orders_exchange_only_detected' => (static function () use ($context) {
                $accountName = is_string($context['account_name'] ?? null) ? $context['account_name'] : 'account';
                $exchange = is_string($context['exchange'] ?? null) ? $context['exchange'] : 'exchange';
                $orphans = is_array($context['orphans'] ?? null) ? $context['orphans'] : [];
                $count = isset($context['orphan_count']) ? (int) $context['orphan_count'] : count($orphans);
                $lines = [];

                foreach ($orphans as $orphan) {
                    if (! is_array($orphan)) {
                        continue;
                    }

                    $symbol = is_string($orphan['symbol'] ?? null) ? $orphan['symbol'] : 'unknown';
                    $type = is_string($orphan['type'] ?? null) ? $orphan['type'] : '?';
                    $exchangeOrderId = (string) ($orphan['exchange_order_id'] ?? '?');
                    $lines[] = "  • {$symbol} {$type} — exchange order {$exchangeOrderId}";
                }

                $orderBody = $lines === [] ? '(details unavailable)' : implode("\n", $lines);

                return [
                    'severity' => NotificationSeverity::Critical,
                    'title' => 'Untracked Exchange Orders Detected',
                    'emailMessage' => "{$count} open exchange order(s) have no matching Kraite order row.\n\n".
                        "Account: {$accountName} ({$exchange})\n\n".
                        "Orders:\n{$orderBody}\n\n".
                        'No automatic cancellation was made. Verify ownership before changing them.',
                    'pushoverMessage' => "CRITICAL: {$count} untracked exchange order(s) on {$accountName}",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 1,
                ];
            })(),

            'account_drift_snapshot_failed' => (static function () use ($context) {
                $accountName = is_string($context['account_name'] ?? null) ? $context['account_name'] : 'account';
                $exchange = is_string($context['exchange'] ?? null) ? $context['exchange'] : 'exchange';
                $rawError = is_string($context['api_error'] ?? null) ? $context['api_error'] : 'unknown API failure';
                $apiError = preg_replace(
                    '/([?&](?:signature|sign|api_key|apikey|api_secret|passphrase|password|access_token)=)[^&\\s`]+/i',
                    '$1'.ApiLogSanitizer::REDACTION_PLACEHOLDER,
                    $rawError,
                ) ?? 'redacted API failure';

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => 'Drift Snapshot Incomplete',
                    'emailMessage' => "Kraite could not assemble a complete exchange snapshot, so no drift conclusion was made.\n\n".
                        "Account: {$accountName} ({$exchange})\n".
                        "Failure: {$apiError}\n\n".
                        'Existing positions and orders were not changed. Investigate repeated snapshot failures.',
                    'pushoverMessage' => "Drift snapshot unavailable for {$accountName}; no drift conclusion made",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 0,
                ];
            })(),

            'position_drift_detected' => (static function () use ($context) {
                $pair = is_string($context['pair'] ?? null) ? $context['pair'] : 'unknown';
                $direction = is_string($context['direction'] ?? null) ? $context['direction'] : '?';
                $accountName = is_string($context['account_name'] ?? null) ? $context['account_name'] : 'account';
                $exchange = is_string($context['exchange'] ?? null) ? $context['exchange'] : 'exchange';
                $pairStatus = is_string($context['pair_status'] ?? null) ? $context['pair_status'] : 'drift';
                $positionDriftFields = is_array($context['position_drift_fields'] ?? null) ? $context['position_drift_fields'] : [];
                $orderDrifts = is_array($context['order_drifts'] ?? null) ? $context['order_drifts'] : [];
                $positionId = isset($context['position_id']) ? (int) $context['position_id'] : null;

                $orderDriftLines = [];
                foreach ($orderDrifts as $od) {
                    $type = is_string($od['type'] ?? null) ? $od['type'] : '?';
                    $status = is_string($od['status'] ?? null) ? $od['status'] : '?';
                    $fields = is_array($od['drift_fields'] ?? null) ? implode(',', $od['drift_fields']) : '';
                    $orderDriftLines[] = "  • {$type} ({$status})".($fields !== '' ? " — fields: {$fields}" : '');
                }
                $orderDriftBody = empty($orderDriftLines) ? '(none)' : implode("\n", $orderDriftLines);

                $positionDriftBody = empty($positionDriftFields)
                    ? '(none)'
                    : implode(', ', $positionDriftFields);

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => 'Position Drift Detected',
                    'emailMessage' => "Drift detected on position #{$positionId} {$pair} {$direction}.\n\n".
                        "Account: {$accountName} ({$exchange})\n".
                        "Pair status: {$pairStatus}\n".
                        "Position-level drift fields: {$positionDriftBody}\n\n".
                        "Order-level drifts:\n{$orderDriftBody}\n\n".
                        "The drift spotter is alert-only and did not change orders. The scheduled sync-orders workflow should reconcile transient differences; investigate repeated alerts.\n\n".
                        "Inspect:\n[CMD]SELECT id, type, side, status, price, quantity, updated_at FROM orders WHERE position_id = {$positionId} ORDER BY id;[/CMD]",
                    'pushoverMessage' => "Drift: {$pair} {$direction} ({$accountName}) — ".count($orderDrifts).' order drift(s); alert-only',
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 0,
                ];
            })(),

            // Orphan open orders attached to a non-active position (closed,
            // cancelled, or failed). The spotter splits orphans into two
            // tracks at detection:
            //   • Ghost (no exchange_order_id) — never reached the
            //     exchange. Marked CANCELLED in DB inline by the spotter
            //     since apiCancel has nothing to act on.
            //   • Real algo (is_algo + exchange_order_id) — the spotter
            //     dispatches CancelSingleAlgoOrderJob to clean them on
            //     the exchange.
            // The notification reports BOTH counts so the operator sees
            // what the spotter took care of automatically vs what was
            // dispatched async to Horizon.
            'position_orphan_orders_detected' => (static function () use ($context) {
                $pair = is_string($context['pair'] ?? null) ? $context['pair'] : 'unknown';
                $direction = is_string($context['direction'] ?? null) ? $context['direction'] : '?';
                $accountName = is_string($context['account_name'] ?? null) ? $context['account_name'] : 'account';
                $exchange = is_string($context['exchange'] ?? null) ? $context['exchange'] : 'exchange';
                $positionStatus = is_string($context['position_status'] ?? null) ? $context['position_status'] : 'closed';
                $orphanOrders = is_array($context['orphan_orders'] ?? null) ? $context['orphan_orders'] : [];
                $positionId = isset($context['position_id']) ? (int) $context['position_id'] : null;
                $ghostsCancelled = isset($context['ghosts_cancelled_in_db']) ? (int) $context['ghosts_cancelled_in_db'] : 0;
                $lifecycleDispatched = ! empty($context['cancel_lifecycle_dispatched']);

                $orderLines = [];
                foreach ($orphanOrders as $oo) {
                    $oid = isset($oo['id']) ? (int) $oo['id'] : 0;
                    $type = is_string($oo['type'] ?? null) ? $oo['type'] : '?';
                    $side = is_string($oo['side'] ?? null) ? $oo['side'] : '?';
                    $status = is_string($oo['status'] ?? null) ? $oo['status'] : '?';
                    $isGhost = ! empty($oo['is_ghost']);
                    $tag = $isGhost ? ' [ghost]' : '';

                    // Exchange-side ids if present — operator can paste
                    // these straight into the exchange UI's order search.
                    $exchangeOrderId = is_string($oo['exchange_order_id'] ?? null)
                        ? $oo['exchange_order_id']
                        : null;
                    $clientOrderId = is_string($oo['client_order_id'] ?? null)
                        ? $oo['client_order_id']
                        : null;

                    $idParts = [];
                    if ($exchangeOrderId !== null && $exchangeOrderId !== '') {
                        $idParts[] = "exch:{$exchangeOrderId}";
                    }
                    if ($clientOrderId !== null && $clientOrderId !== '') {
                        $idParts[] = "client:{$clientOrderId}";
                    }
                    $idSuffix = $idParts === [] ? '' : '  '.implode(' ', $idParts);

                    $orderLines[] = "  • #{$oid} {$type} {$side} ({$status}){$tag}{$idSuffix}";
                }
                $orderBody = empty($orderLines) ? '(none)' : implode("\n", $orderLines);
                $count = count($orphanOrders);

                // Compact order-id summary for the Pushover body —
                // a single line with the local Order id(s) so the
                // operator can paste straight into the admin UI's
                // order search without opening the email. Format:
                // single order  → "order #1219 (exch:29235944015)"
                // multi orders  → "orders #1219, #1220, #1221"
                $orderIdSummary = '(none)';
                if (! empty($orphanOrders)) {
                    if ($count === 1) {
                        $oo = $orphanOrders[0] ?? [];
                        $oid = isset($oo['id']) ? (int) $oo['id'] : 0;
                        $exch = is_string($oo['exchange_order_id'] ?? null) && $oo['exchange_order_id'] !== ''
                            ? $oo['exchange_order_id']
                            : null;
                        $orderIdSummary = $exch !== null
                            ? "order #{$oid} (exch:{$exch})"
                            : "order #{$oid}";
                    } else {
                        $idsCsv = implode(
                            ', ',
                            array_map(
                                static fn (array $oo): string => '#'.(isset($oo['id']) ? (int) $oo['id'] : 0),
                                $orphanOrders
                            )
                        );
                        $orderIdSummary = "orders {$idsCsv}";
                    }
                }

                $actions = [];
                if ($ghostsCancelled > 0) {
                    $actions[] = "{$ghostsCancelled} marked CANCELLED in DB (ghosts — never on exchange)";
                }
                if ($lifecycleDispatched) {
                    $actions[] = 'cancel-orphan-orders lifecycle dispatched (covers regular + algo orders)';
                }
                $actionsBody = empty($actions)
                    ? '(none — orders surfaced for manual review)'
                    : "\n  • ".implode("\n  • ", $actions);
                $actionsSummary = empty($actions) ? 'no auto-action' : implode(' + ', $actions);

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => 'Orphan Orders Detected',
                    'emailMessage' => "Position #{$positionId} {$pair} {$direction} is `{$positionStatus}` but still carries {$count} open order(s) in our DB.\n\n".
                        "Account: {$accountName} ({$exchange})\n\n".
                        "Orphan orders:\n{$orderBody}\n\n".
                        "Spotter actions:{$actionsBody}",
                    'pushoverMessage' => "Orphan: {$pair} {$direction} ({$accountName}) — {$orderIdSummary}; {$actionsSummary}",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 0,
                ];
            })(),

            // Structural integrity break on an `active` position:
            // one or more of the expected order rows (1 MARKET +
            // N LIMIT + 1 PROFIT-* + 1 STOP-MARKET) is either absent
            // or sitting in CANCELLED / EXPIRED / REJECTED. By the
            // time a position is `active`, that whole set must already
            // be live, so any gap is a real anomaly. The spotter has
            // already flipped `kraite.allow_opening_positions = false`
            // to halt new opens globally; recovery is operator-driven.
            'position_structure_broken' => (static function () use ($context) {
                $pair = is_string($context['pair'] ?? null) ? $context['pair'] : 'unknown';
                $direction = is_string($context['direction'] ?? null) ? $context['direction'] : '?';
                $accountName = is_string($context['account_name'] ?? null) ? $context['account_name'] : 'account';
                $exchange = is_string($context['exchange'] ?? null) ? $context['exchange'] : 'exchange';
                $positionId = isset($context['position_id']) ? (int) $context['position_id'] : null;
                $expectedLimits = isset($context['expected_limit_orders']) ? (int) $context['expected_limit_orders'] : 0;
                $missing = is_array($context['missing'] ?? null) ? $context['missing'] : [];

                $missingLines = [];
                foreach ($missing as $key => $label) {
                    $keyStr = is_string($key) ? $key : (string) $key;
                    $labelStr = is_string($label) ? $label : (string) $label;
                    $missingLines[] = "  • {$keyStr} — {$labelStr}";
                }
                $missingBody = empty($missingLines) ? '(none)' : implode("\n", $missingLines);

                $missingShort = empty($missing) ? 'none' : implode(', ', array_keys($missing));

                return [
                    'severity' => NotificationSeverity::Critical,
                    'title' => 'Position Structure Broken — Opens Halted',
                    'emailMessage' => "Active position #{$positionId} {$pair} {$direction} is missing one or more of its expected orders.\n\n".
                        "Account: {$accountName} ({$exchange})\n".
                        "Expected limit orders (snapshot): {$expectedLimits}\n\n".
                        "Missing components:\n{$missingBody}\n\n".
                        "Action taken automatically: `kraite.allow_opening_positions` flipped to FALSE — every new-position open is now halted globally.\n\n".
                        "Recovery is manual. Inspect the position, fix the missing order(s), then flip the flag back to TRUE to resume opens.\n\n".
                        "Inspect:\n[CMD]SELECT id, type, side, status, price, quantity, updated_at FROM orders WHERE position_id = {$positionId} ORDER BY id;[/CMD]",
                    'pushoverMessage' => "🚨 Structure broken: #{$positionId} {$pair} {$direction} ({$accountName}) — missing {$missingShort}. Opens HALTED globally.",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 1,
                ];
            })(),

            'recovery_completed' => (function () use ($context) {
                $detail = (string) ($context['detail'] ?? '(no detail)');
                $snapshotPath = $context['snapshot_path'] ?? null;
                $warningsCount = (int) ($context['warnings_count'] ?? 0);

                $title = '✅ Recovery Completed';

                $body = "kraite:recover-positions finished.\n\n{$detail}";

                if ($snapshotPath !== null) {
                    $body .= "\n\nSnapshot: {$snapshotPath}";
                }

                if ($warningsCount > 0) {
                    $body .= "\n\nWarnings: {$warningsCount} (see scheduler.log)";
                }

                return [
                    'severity' => NotificationSeverity::Info,
                    'title' => $title,
                    'emailMessage' => $body,
                    'pushoverMessage' => $body,
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 0,
                ];
            })(),

            'kraite_production_monitor' => (function () use ($context) {
                $signal = mb_trim((string) ($context['signal'] ?? 'unknown_signal'));
                $issue = mb_trim((string) ($context['issue'] ?? 'production issue detected'));
                $cause = mb_trim((string) ($context['cause'] ?? 'unconfirmed'));
                $action = mb_trim((string) ($context['action'] ?? 'operator review'));
                $executed = ($context['executed'] ?? false) === true;
                $resolved = ($context['resolved'] ?? false) === true;
                $title = $resolved ? 'KRAITE MONITOR RECOVERY' : 'KRAITE MONITOR';
                $message = "[KRAITE MONITOR] {$issue} | cause: {$cause} | action: {$action} | executed: ".($executed ? 'yes' : 'no')." | signal: {$signal}";

                return [
                    'severity' => $resolved ? NotificationSeverity::Info : NotificationSeverity::High,
                    'title' => $title,
                    'emailMessage' => $message,
                    'pushoverMessage' => $message,
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => $resolved ? -1 : 1,
                ];
            })(),

            'system_health_alert' => (function () use ($context) {
                $signal = (string) ($context['signal'] ?? 'unknown_signal');
                $severityValue = (string) ($context['severity'] ?? 'high');
                $title = (string) ($context['title'] ?? 'System health alert');
                $detail = (string) ($context['detail'] ?? '(no detail)');
                $detectedAt = (string) ($context['detected_at'] ?? '');

                $normalisedSeverity = mb_strtolower($severityValue);

                $severityEnum = match ($normalisedSeverity) {
                    'critical' => NotificationSeverity::Critical,
                    'medium' => NotificationSeverity::Medium,
                    'low' => NotificationSeverity::Info,
                    default => NotificationSeverity::High,
                };

                // Severity → Pushover priority. Critical and high both
                // map to 1 (bypass quiet hours, alert sound) — these are
                // page-now signals. Medium stays at 0 (normal default).
                // Low / unknown-non-default tokens map to -1 (quiet) so
                // routine info doesn't interrupt. Emergency priority 2
                // (repeat-until-ack) is deliberately NOT used: cron-
                // driven alerts shouldn't demand interactive ack.
                $priority = match ($normalisedSeverity) {
                    'critical', 'high' => 1,
                    'medium' => 0,
                    'low' => -1,
                    default => 1,
                };

                $emailBody = "{$title}\n\n{$detail}";
                if ($detectedAt !== '') {
                    $emailBody .= "\n\nDetected at: {$detectedAt}";
                }
                $emailBody .= "\nSignal: {$signal}";

                return [
                    'severity' => $severityEnum,
                    'title' => $title,
                    'emailMessage' => $emailBody,
                    'pushoverMessage' => "[{$severityValue}] {$title}\n{$detail}",
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => $priority,
                ];
            })(),

            'binance_user_data_account_connected' => (function () use ($context) {
                $accountId = (string) ($context['account_id'] ?? 'unknown');
                $accountName = (string) ($context['account_name'] ?? 'unknown');
                $body = "User-data WebSocket opened for `{$accountName}` (account #{$accountId}).";

                return [
                    'severity' => NotificationSeverity::Info,
                    'title' => "Binance user-data stream connected — {$accountName}",
                    'emailMessage' => $body,
                    'pushoverMessage' => $body,
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => -1,
                ];
            })(),

            'binance_user_data_daemon_online' => (function () use ($context) {
                $accountCount = (int) ($context['account_count'] ?? 0);
                $pid = (string) ($context['pid'] ?? 'unknown');
                $noun = $accountCount === 1 ? 'account' : 'accounts';
                $body = "User-data daemon (pid {$pid}) is online and bringing {$accountCount} {$noun} online (connects are staggered to avoid a reconnect burst).\n\nThis single summary replaces the previous one-notification-per-account behaviour, so a daemon restart no longer floods the channel at fleet scale. Individual accounts that FAIL to connect still page separately.";

                return [
                    'severity' => NotificationSeverity::Info,
                    'title' => "Binance user-data daemon online — {$accountCount} {$noun}",
                    'emailMessage' => $body,
                    'pushoverMessage' => $body,
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => -1,
                ];
            })(),

            'binance_user_data_account_init_failed' => (function () use ($context) {
                $accountId = (string) ($context['account_id'] ?? 'unknown');
                $accountName = (string) ($context['account_name'] ?? 'unknown');
                $error = (string) ($context['error'] ?? '(no detail)');
                $body = "Could not initialise the user-data WebSocket for `{$accountName}` (account #{$accountId}).\n\nReason: {$error}\n\nOther accounts on this daemon stay alive; the failing account is retried on the next 60-second discovery sweep.";

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => "Binance user-data init failed — {$accountName}",
                    'emailMessage' => $body,
                    'pushoverMessage' => $body,
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 1,
                ];
            })(),

            'binance_user_data_listen_key_expired' => (function () use ($context) {
                $accountId = (string) ($context['account_id'] ?? 'unknown');
                $accountName = (string) ($context['account_name'] ?? 'unknown');
                $body = "Binance pushed a `listenKeyExpired` frame for `{$accountName}` (account #{$accountId}). The daemon is re-initialising the WebSocket automatically. Frequent firings on the same account suggest aggressive Binance-side key invalidation — investigate the API-key configuration.";

                return [
                    'severity' => NotificationSeverity::Medium,
                    'title' => "Binance listenKey expired — {$accountName}",
                    'emailMessage' => $body,
                    'pushoverMessage' => $body,
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 0,
                ];
            })(),

            'binance_user_data_account_reaped' => (function () use ($context) {
                $accountId = (string) ($context['account_id'] ?? 'unknown');
                $body = "User-data daemon reaped account #{$accountId} — the account is no longer eligible for the user-data stream (deleted, deactivated, or API keys removed). The per-account WebSocket has been closed and the listenKey row deleted.";

                return [
                    'severity' => NotificationSeverity::Info,
                    'title' => "Binance user-data account reaped — #{$accountId}",
                    'emailMessage' => $body,
                    'pushoverMessage' => $body,
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => -1,
                ];
            })(),

            'binance_user_data_memory_restart' => (function () use ($context) {
                $memoryBytes = (int) ($context['memory_bytes'] ?? 0);
                $limitBytes = (int) ($context['limit_bytes'] ?? 0);
                $pid = (string) ($context['pid'] ?? 'unknown');
                $memoryMb = number_format($memoryBytes / 1048576, 1);
                $limitMb = number_format($limitBytes / 1048576, 1);
                $body = "User-data daemon (pid {$pid}) exceeded its memory ceiling and is exiting for supervisor restart.\n\nProcess memory: {$memoryMb} MB\nLimit: {$limitMb} MB\n\nSupervisor will respawn the daemon and re-initialise every account.";

                return [
                    'severity' => NotificationSeverity::Medium,
                    'title' => 'Binance user-data daemon — memory restart',
                    'emailMessage' => $body,
                    'pushoverMessage' => $body,
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 0,
                ];
            })(),

            'binance_listen_key_keepalive_failed' => (function () use ($context) {
                $accountId = (string) ($context['account_id'] ?? 'unknown');
                $accountName = (string) ($context['account_name'] ?? 'unknown');
                $failureCount = (int) ($context['failure_count'] ?? 0);
                $error = (string) ($context['error'] ?? '(no detail)');
                $body = "Three consecutive listenKey keepalive failures for `{$accountName}` (account #{$accountId}). Without a successful refresh the listenKey will hit Binance's 60-minute hard expiry and the user-data WebSocket will die.\n\nFailure count: {$failureCount}\nLast error: {$error}";

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => "Binance listenKey keepalive failed — {$accountName}",
                    'emailMessage' => $body,
                    'pushoverMessage' => $body,
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 1,
                ];
            })(),

            'binance_listen_key_stale' => (function () use ($context) {
                $accountId = (string) ($context['account_id'] ?? 'unknown');
                $accountName = (string) ($context['account_name'] ?? 'unknown');
                $reason = (string) ($context['reason'] ?? 'unknown');
                $detail = (string) ($context['detail'] ?? '(no detail)');
                $body = "Binance user-data health is degraded for `{$accountName}` (account #{$accountId}).\n\nSignal: {$reason}\nDetail: {$detail}\n\nOrder updates may be falling back to polling until this is healthy.";

                return [
                    'severity' => NotificationSeverity::High,
                    'title' => "Binance user-data heartbeat stale — {$accountName}",
                    'emailMessage' => $body,
                    'pushoverMessage' => $body,
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'priority' => 1,
                ];
            })(),

            'registration_welcome' => (static function () use ($context, $exchangeTitle, $user) {
                $dashboardUrl = is_string($context['dashboard_url'] ?? null)
                    ? $context['dashboard_url']
                    : mb_rtrim((string) config('kraite.admin_url'), '/');
                $hasExistingActivity = ($context['has_existing_activity'] ?? false) === true;
                $greeting = $user !== null && filled($user->name)
                    ? "Welcome to Kraite, {$user->name}!"
                    : 'Welcome to Kraite!';

                $exchangeState = $hasExistingActivity
                    ? [
                        'type' => 'callout',
                        'variant' => 'warning',
                        'label' => 'Existing trades detected',
                        'body' => "We detected open positions or limit orders in your {$exchangeTitle} futures account. Kraite will not touch them and will use only your available balance. The bot works best when it starts with no existing positions or limit orders. Close or cancel them when appropriate; Kraite will detect when your account is clear.",
                    ]
                    : [
                        'type' => 'callout',
                        'variant' => 'success',
                        'label' => 'Exchange ready',
                        'body' => "We did not detect existing positions or limit orders in your {$exchangeTitle} futures account. Kraite can work with your available futures balance immediately.",
                    ];

                return [
                    'severity' => null,
                    'title' => 'Welcome to Kraite',
                    'emailMessage' => 'Your Kraite trading account is active. Review how trading starts and the important risk information in this email.',
                    'pushoverMessage' => 'Your Kraite trading account is active.',
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'emailBlocks' => [
                        ['type' => 'heading', 'text' => $greeting, 'size' => 'md'],
                        ['type' => 'paragraph', 'text' => 'We are genuinely happy to have you trading with us. Your setup is complete and your Kraite automation is ready.'],
                        ['type' => 'heading', 'text' => 'How trading starts', 'size' => 'sm'],
                        ['type' => 'paragraph', 'text' => 'Kraite starts on the next trading cycle. It scans for opportunities when prices rise or fall, builds trades in stages, manages profit and loss limits, and puts closed-trade profits back to work automatically. Your funds remain in your exchange account.'],
                        $exchangeState,
                        [
                            'type' => 'callout',
                            'variant' => 'danger',
                            'label' => 'Trading risk',
                            'body' => "Crypto trading carries a high risk of loss. No strategy is perfect. You can lose some or all of the money allocated to trading. Kraite's signals, automated actions, notifications, and results are not financial advice.",
                        ],
                        ['type' => 'button', 'href' => $dashboardUrl, 'label' => 'Open your dashboard', 'variant' => 'primary'],
                        ['type' => 'fineprint', 'text' => 'Trade responsibly and use only money you can afford to lose.'],
                    ],
                ];
            })(),

            'private_beta_email_verification' => (static function () use ($context) {
                $verificationUrl = is_string($context['verification_url'] ?? null)
                    ? $context['verification_url']
                    : '#';

                return [
                    'severity' => null,
                    'title' => 'Verify your email',
                    'emailMessage' => "Confirm your Kraite email address at: {$verificationUrl}",
                    'pushoverMessage' => 'Confirm your Kraite email address',
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'emailBlocks' => [
                        ['type' => 'paragraph', 'text' => 'Hi there,'],
                        ['type' => 'paragraph', 'text' => 'We need you to confirm your email address, for security reasons. Click the button below to verify and we will be able to reach you again from this address.'],
                        ['type' => 'button', 'href' => $verificationUrl, 'label' => 'Verify Email', 'variant' => 'primary'],
                        ['type' => 'paragraph', 'text' => "If the button does not work, copy and paste this link into your browser:\n{$verificationUrl}"],
                        ['type' => 'fineprint', 'text' => "If you didn't sign up for Kraite, you can safely ignore this email."],
                    ],
                ];
            })(),

            'private_beta_welcome_password_reset' => (static function () use ($context, $user) {
                $resetUrl = is_string($context['reset_url'] ?? null)
                    ? $context['reset_url']
                    : '#';
                $expireMinutes = (int) ($context['expire_minutes'] ?? 60);
                $greeting = $user !== null && filled($user->name)
                    ? "Welcome to Kraite, {$user->name}!"
                    : 'Welcome to Kraite!';

                return [
                    'severity' => null,
                    'title' => 'Welcome to Kraite — set your password',
                    'emailMessage' => "You're in. Set your password at: {$resetUrl} (link expires in {$expireMinutes} minutes).",
                    'pushoverMessage' => 'Your Kraite private beta access is ready — set your password.',
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'emailBlocks' => [
                        ['type' => 'heading', 'text' => $greeting, 'size' => 'md'],
                        ['type' => 'paragraph', 'text' => "You've been approved into the Kraite private beta. Click the button below to set your password and sign in."],
                        ['type' => 'button', 'href' => $resetUrl, 'label' => 'Set your password', 'variant' => 'primary'],
                        ['type' => 'fineprint', 'text' => "This link will expire in {$expireMinutes} minutes. If it expires, request a fresh reset on the admin sign-in page."],
                    ],
                ];
            })(),

            'password_reset' => (static function () use ($context, $user) {
                $resetUrl = is_string($context['reset_url'] ?? null)
                    ? $context['reset_url']
                    : '#';
                $expireMinutes = (int) ($context['expire_minutes'] ?? 60);
                $greeting = $user !== null && filled($user->name) ? "Hi {$user->name}," : 'Hi there,';

                return [
                    'severity' => null,
                    'title' => 'Reset your Kraite password',
                    'emailMessage' => "Reset your Kraite password at: {$resetUrl} (link expires in {$expireMinutes} minutes).",
                    'pushoverMessage' => 'Kraite password reset link sent.',
                    'actionUrl' => null,
                    'actionLabel' => null,
                    'emailBlocks' => [
                        ['type' => 'paragraph', 'text' => $greeting],
                        ['type' => 'paragraph', 'text' => 'You requested a password reset for your Kraite account. Click the button below to set a new password.'],
                        ['type' => 'button', 'href' => $resetUrl, 'label' => 'Reset password', 'variant' => 'primary'],
                        ['type' => 'fineprint', 'text' => "This link will expire in {$expireMinutes} minutes. If you didn't request this, you can safely ignore this email — your password won't change."],
                    ],
                ];
            })(),

            // Fail loud on unknown canonicals. Previously this returned a
            // generic placeholder notification — meaning a typo at a call
            // site shipped an incoherent live notification with no runtime
            // error, masking the bug. Better to throw at build time so the
            // dispatcher logs/notifies at the call site (which knows the
            // canonical) rather than ship junk to admin/user.
            default => throw new InvalidArgumentException(
                "NotificationMessageBuilder: unknown canonical `{$canonicalString}` — add a match arm or fix the call site."
            ),
        };
    }

    /**
     * Get the API management URL for an exchange.
     */
    private static function getApiManagementUrl(string $exchange): ?string
    {
        return match (mb_strtolower($exchange)) {
            'binance' => 'https://www.binance.com/en/my/settings/api-management',
            'bybit' => 'https://www.bybit.com/app/user/api-management',
            default => null,
        };
    }

    /**
     * Get the exchange status/announcement URL.
     */
    private static function getExchangeStatusUrl(string $exchange): ?string
    {
        return match (mb_strtolower($exchange)) {
            'binance' => 'https://www.binance.com/en/support/announcement/system',
            'bybit' => 'https://www.bybit.com/en/announcement-info?category=latest_activities',
            default => null,
        };
    }

    /**
     * Get the exchange futures trading URL (for login/position management).
     */
    private static function getExchangeFuturesUrl(string $exchange): ?string
    {
        return match (mb_strtolower($exchange)) {
            'binance' => 'https://www.binance.com/en/futures',
            'bybit' => 'https://www.bybit.com/trade/usdt',
            default => null,
        };
    }
}
