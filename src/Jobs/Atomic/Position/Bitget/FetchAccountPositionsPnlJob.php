<?php

declare(strict_types=1);

namespace Kraite\Core\Jobs\Atomic\Position\Bitget;

use Illuminate\Support\Collection;
use Kraite\Core\Enums\BitgetAccountMode;
use Kraite\Core\Jobs\Atomic\Position\FetchAccountPositionsPnlJob as BaseFetchAccountPositionsPnlJob;
use Kraite\Core\Models\Position;
use Kraite\Core\Support\ApiDataMappers\Bitget\BitgetProductContext;

/**
 * FetchAccountPositionsPnlJob (Atomic) - Bitget
 *
 * Fetches exchange-reported net PnL per position from Bitget's history-position endpoint.
 * Matches positions by symbol + direction + time window overlap.
 */
class FetchAccountPositionsPnlJob extends BaseFetchAccountPositionsPnlJob
{
    private const int MAX_UNIFIED_HISTORY_WINDOW_MS = 30 * 24 * 60 * 60 * 1000;

    public function computeApiable(): array
    {
        $positions = Position::where('account_id', $this->account->id)
            ->where('status', 'closed')
            ->whereNull('pnl')
            ->whereNotNull('opened_at')
            ->whereNotNull('closed_at')
            ->where('closed_at', '>', now()->subMonths(3))
            ->get();

        if ($positions->isEmpty()) {
            return [
                'account_id' => $this->account->id,
                'positions_processed' => 0,
                'message' => 'No positions pending PnL fetch.',
            ];
        }

        $earliestOpen = $positions->min('opened_at');
        $latestClose = $positions->max('closed_at');

        $exchangePositions = $this->queryHistoryFromExchange(
            $earliestOpen->getTimestampMs(),
            $latestClose->addMinutes(5)->getTimestampMs()
        );

        $updated = 0;
        $skipped = 0;

        $matches = $this->matchExchangePositions($positions, $exchangePositions);

        foreach ($positions as $position) {
            $matched = $matches[$position->id] ?? null;

            if ($matched === null) {
                $skipped++;

                continue;
            }

            $netProfit = $matched['netProfit'] ?? null;

            if ($netProfit === null) {
                $skipped++;

                continue;
            }

            $this->persistPnl($position, (string) $netProfit);
            $updated++;
        }

        return [
            'account_id' => $this->account->id,
            'positions_processed' => $positions->count(),
            'updated' => $updated,
            'skipped' => $skipped,
        ];
    }

    /**
     * Give every local position its own Bitget history-position row, by
     * symbol + direction + time overlap. Consecutive positions can touch the
     * same row, so the pair with the longest overlap is settled first and
     * its row is not used again.
     *
     * @param  Collection<int, Position>  $positions
     * @param  array<int, array<string, mixed>>  $exchangePositions
     * @return array<int, array<string, mixed>> position id => exchange row
     */
    private function matchExchangePositions(Collection $positions, array $exchangePositions): array
    {
        $pairs = [];

        foreach ($positions as $position) {
            foreach ($exchangePositions as $index => $exchangePosition) {
                $overlap = $this->overlapMs($position, $exchangePosition);

                if ($overlap !== null) {
                    $pairs[] = [$overlap, $position->id, $index];
                }
            }
        }

        usort($pairs, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        $matches = [];
        $usedRows = [];

        foreach ($pairs as [, $positionId, $index]) {
            if (! isset($matches[$positionId]) && ! isset($usedRows[$index])) {
                $matches[$positionId] = $exchangePositions[$index];
                $usedRows[$index] = true;
            }
        }

        return $matches;
    }

    /**
     * Shared time of a local and an exchange position, or null when they are
     * not the same coin and direction or never overlap.
     *
     * @param  array<string, mixed>  $exchangePosition
     */
    private function overlapMs(Position $position, array $exchangePosition): ?int
    {
        $symbol = mb_strtoupper((string) ($exchangePosition['symbol'] ?? ''));
        $side = mb_strtolower((string) ($exchangePosition['holdSide'] ?? $exchangePosition['posSide'] ?? ''));

        if ($symbol !== mb_strtoupper((string) $position->parsed_trading_pair)
            || $side !== mb_strtolower((string) $position->direction)) {
            return null;
        }

        $overlap = min(
            (int) ($exchangePosition['utime'] ?? $exchangePosition['updatedTime'] ?? 0),
            $position->closed_at->getTimestampMs(),
        ) - max(
            (int) ($exchangePosition['ctime'] ?? $exchangePosition['createdTime'] ?? 0),
            $position->opened_at->getTimestampMs(),
        );

        return $overlap >= 0 ? $overlap : null;
    }

    /**
     * Query historical positions from Bitget. Extracted for testability.
     */
    protected function queryHistoryFromExchange(int $startTime, int $endTime): array
    {
        $context = BitgetProductContext::fromQuote($this->account->trading_quote);

        if ($this->account->resolveBitgetAccountMode() === BitgetAccountMode::Unified) {
            return $this->queryUnifiedHistory($context->productType, $startTime, $endTime);
        }

        $response = $this->account->apiQueryHistoryPositions(
            productType: $context->productType,
            startTime: $startTime,
            endTime: $endTime
        );

        $result = $response->result;

        if (is_array($result) && isset($result['data']['list'])) {
            return $result['data']['list'];
        }

        if (is_array($result) && isset($result['list'])) {
            return $result['list'];
        }

        return [];
    }

    /** @return array<int, array<string, mixed>> */
    private function queryUnifiedHistory(string $productType, int $startTime, int $endTime): array
    {
        $positions = [];
        $windowStart = $startTime;

        while ($windowStart <= $endTime) {
            $windowEnd = min($windowStart + self::MAX_UNIFIED_HISTORY_WINDOW_MS, $endTime);
            $cursor = null;

            do {
                $response = $this->account->apiQueryHistoryPositions(
                    productType: $productType,
                    startTime: $windowStart,
                    endTime: $windowEnd,
                    cursor: $cursor,
                );
                $result = is_array($response->result) ? $response->result : [];
                $page = data_get($result, 'data.list', []);

                if (is_array($page)) {
                    $positions = [...$positions, ...$page];
                }

                $nextCursor = data_get($result, 'data.cursor');
                $nextCursor = is_string($nextCursor) && $nextCursor !== '' ? $nextCursor : null;

                if ($page === [] || $nextCursor === $cursor) {
                    $nextCursor = null;
                }

                $cursor = $nextCursor;
            } while ($cursor !== null);

            if ($windowEnd === $endTime) {
                break;
            }

            $windowStart = $windowEnd + 1;
        }

        return $positions;
    }
}
