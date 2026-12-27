<?php

declare(strict_types=1);

namespace Kraite\Core\Commands;

use Kraite\Core\Models\Account;
use Kraite\Core\Models\ApiSystem;
use StepDispatcher\Support\BaseCommand;
use UnexpectedValueException;

final class UpdateRecvwindowSafetyDurationCommand extends BaseCommand
{
    protected $signature = 'kraite:update-recvwindow-safety-duration';

    protected $description = 'Updates the API system recvwindow duration (for now only works for Binance)';

    public function handle(): int
    {
        // Fetch the Binance admin account
        $account = Account::admin('binance');

        // Get the server time from Binance API via the admin account
        $response = $account->withApi()->serverTime();
        $payload = json_decode((string) $response->getBody(), associative: true);
        $serverTime = is_array($payload) ? ($payload['serverTime'] ?? null) : null;

        if (! is_numeric($serverTime)) {
            throw new UnexpectedValueException('Binance returned no server time; the recvWindow margin is unchanged.');
        }

        // Get current system time in milliseconds
        $systemTime = (int) (microtime(true) * 1000);

        // Calculate the time difference in milliseconds
        $timeDifferenceMs = abs($systemTime - (int) $serverTime);

        // Add 50% safety margin to the time difference
        $recvWindowMargin = $timeDifferenceMs + ($timeDifferenceMs * 0.50); // 50% safety margin

        // Ensure the recvWindowMargin is at least 2000
        $recvWindowMargin = (int) ceil(max($recvWindowMargin, 2000));

        // Update the `recvwindow_margin` in the `api_systems` table
        ApiSystem::canonical('binance')->update([
            'recvwindow_margin' => $recvWindowMargin,
            'updated_at' => now(),
        ]);

        return 0;
    }
}
