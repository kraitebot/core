<?php

declare(strict_types=1);

namespace Kraite\Core\Support\Notifications;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Kraite\Core\Support\SecretMasker;
use Throwable;

/**
 * Sends the one-off Telegram message that confirms a paired chat.
 *
 * This is a pairing acknowledgement, not an alert, so it does not use the
 * notification throttles. A failure is logged and never reaches the save
 * that caused it. The bot token is part of the address and stays out of the
 * log.
 */
final class TelegramPairingNotifier
{
    private const string API_BASE = 'https://api.telegram.org';

    /**
     * @param  array<string, int|string>  $context  identifies the paired record in the log
     */
    public static function welcome(int|string|null $chatId, string $text, array $context): void
    {
        $token = config('services.telegram-bot-api.token');

        if (! $chatId || ! is_string($token) || $token === '') {
            return;
        }

        try {
            $response = Http::asForm()
                ->connectTimeout(5)
                ->timeout(10)
                ->post(self::API_BASE."/bot{$token}/sendMessage", [
                    'chat_id' => $chatId,
                    'text' => $text,
                    'parse_mode' => 'HTML',
                ]);

            if ($response->successful()) {
                return;
            }

            $error = 'HTTP '.$response->status().': '.(string) $response->json('description');
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }

        Log::warning('Telegram welcome send failed; swallowed', [
            ...$context,
            'error' => SecretMasker::maskUrls(str_replace($token, '[masked]', $error)),
        ]);
    }
}
