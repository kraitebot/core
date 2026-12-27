<?php

declare(strict_types=1);

namespace Kraite\Core\Support\Financial\Concerns;

use Kraite\Core\Support\Financial\Window;

/**
 * The return calculations shared by one account and by the whole fleet.
 * The using class supplies the two daily series and the decimal scale.
 */
trait MeasuresDailyReturns
{
    /**
     * Worst / best / midpoint profitable daily percentages observed
     * in the window. Losing and break-even days remain part of realized
     * performance, but do not become forward-growth assumptions.
     * Midpoint is the simple average of worst and best, not the median
     * of the daily series — chosen for compatibility with the admin
     * projections calculator.
     *
     * @return array{
     *     pessimistic_pct: ?string,
     *     neutral_pct: ?string,
     *     optimistic_pct: ?string,
     *     days_observed: int,
     * }
     */
    public function scenarios(Window $window): array
    {
        $pcts = array_filter(
            $this->dailyPercentages($window),
            static fn (string $pct): bool => bccomp($pct, '0', self::SCALE) > 0,
        );

        if ($pcts === []) {
            return [
                'pessimistic_pct' => null,
                'neutral_pct' => null,
                'optimistic_pct' => null,
                'days_observed' => 0,
            ];
        }

        $values = array_values($pcts);
        sort($values);

        $worst = (string) $values[0];
        $best = (string) end($values);
        $mid = bcdiv(bcadd($worst, $best, 16), '2', self::SCALE);

        return [
            'pessimistic_pct' => $worst,
            'neutral_pct' => $mid,
            'optimistic_pct' => $best,
            'days_observed' => count($pcts),
        ];
    }

    /**
     * Per-day percentage return — `dayTradePnl / thatDaysOpeningWallet`.
     * The denominator moves with the account, so every day is scored
     * against the capital it actually traded: after a deposit the extra
     * euros a bigger wallet earns are divided by that bigger wallet, and
     * the rate stays honest instead of jumping by the transfer ratio.
     * Days without clean closes — or without a wallet anchor — are
     * absent from the map.
     *
     * @return array<string, string> YYYY-MM-DD → decimal pct (0.01 = 1%).
     */
    public function dailyPercentages(Window $window): array
    {
        $anchors = $this->dailyStartWallets($window);

        $out = [];
        foreach ($this->dailyTradePnl($window) as $day => $delta) {
            $anchor = $anchors[$day] ?? null;

            if ($anchor === null || bccomp($anchor, '0', self::SCALE) <= 0) {
                continue;
            }

            $out[$day] = bcdiv($delta, $anchor, self::SCALE);
        }

        return $out;
    }

    /**
     * Realized money delta inside the window — sum of per-position
     * trade PnL across every cleanly-closed position in the window.
     * Returns null when the account closed zero clean positions in
     * the window (caller can decide whether to render "0" or "—").
     */
    public function realizedDelta(Window $window): ?string
    {
        $perDay = $this->dailyTradePnl($window);

        if ($perDay === []) {
            return null;
        }

        $sum = '0';
        foreach ($perDay as $delta) {
            $sum = bcadd($sum, $delta, self::SCALE);
        }

        return $sum;
    }
}
