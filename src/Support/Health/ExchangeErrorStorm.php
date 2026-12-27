<?php

declare(strict_types=1);

namespace Kraite\Core\Support\Health;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Kraite\Core\Models\ApiRequestLog;
use Kraite\Core\Support\Health\Remediation\TradingCooldown;
use Throwable;

/**
 * Counts the exchange errors that can halt new openings, and ends such a halt
 * once the exchange has answered cleanly. The drift check runs it.
 */
final class ExchangeErrorStorm
{
    /**
     * The already-flat close-rejection family. These answers to a close
     * order mean "there was nothing left to close" — routine when a
     * take-profit fills moments before our close path runs. They are
     * self-inflicted and benign, and on 2026-07-27/28 they alone
     * manufactured two exchange_error_storm trips (15-16 rejections in
     * 20 minutes during TP-fill bursts), each parking new openings until
     * an operator cleared the latch. They must never feed the storm
     * counter; genuine exchange degradation still does.
     *
     * @var list<string>
     */
    private const BENIGN_ALREADY_FLAT_SIGNATURES = [
        'ReduceOnly Order is rejected',
        'No position to close',
        'No position available to close',
    ];

    public function __construct(private readonly TradingCooldown $cooldown) {}

    /**
     * Count exchange-facing API failures persisted within the guard window.
     * HTTP failures carry a 4xx/5xx response code. Vendor failures returned
     * inside HTTP 200 responses are recorded through error_message.
     * Already-flat close rejections are excluded — see
     * BENIGN_ALREADY_FLAT_SIGNATURES. Returns null when the history could
     * not be read: that proves neither a storm nor a clean period.
     */
    public function recentErrors(Carbon $since): ?int
    {
        try {
            return ApiRequestLog::query()
                ->where('created_at', '>', $since)
                ->whereHas('apiSystem', fn ($query) => $query->where('is_exchange', true))
                ->where(function ($query): void {
                    $query
                        ->where('http_response_code', '>=', 400)
                        ->orWhereNotNull('error_message');
                })
                ->where(function ($query): void {
                    foreach (self::BENIGN_ALREADY_FLAT_SIGNATURES as $signature) {
                        $query
                            ->where(function ($row) use ($signature): void {
                                $row->whereNull('response')
                                    ->orWhere('response', 'not like', "%{$signature}%");
                            })
                            ->where(function ($row) use ($signature): void {
                                $row->whereNull('error_message')
                                    ->orWhere('error_message', 'not like', "%{$signature}%");
                            });
                    }
                })
                ->count();
        } catch (Throwable $e) {
            Log::warning('[monitor-guard] exchange API error count failed; halt left as it is', [
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Auto-recovery for the guard's OWN exchange_error_storm latch.
     * Scoped strictly: the latch must be active AND the open incident on
     * file must carry the storm trigger — a latch set by hand, or by any
     * other trigger, stays manual. Releases only once the exchange
     * ledger has been completely clean (by the same storm counter, so
     * benign already-flat rejections don't hold recovery hostage) for
     * the full recovery window. 2026-07-27/28: two storm latches parked
     * openings for hours after the errors had stopped, waiting for a
     * human — recovery is now symmetric with the trip.
     */
    public function releaseWhenClean(): bool
    {
        if (! $this->cooldown->isActive()) {
            return false;
        }

        if ($this->cooldown->activeIncidentTrigger() !== 'exchange_error_storm') {
            return false;
        }

        $recoveryMinutes = (int) config('kraite.guard.exchange_error_recovery_minutes', 30);
        $recentErrors = $this->recentErrors(Carbon::now()->subMinutes($recoveryMinutes));

        if ($recentErrors !== 0) {
            return false;
        }

        return $this->cooldown->release('exchange_error_storm_cleared', [
            'clean_minutes' => $recoveryMinutes,
        ]);
    }
}
