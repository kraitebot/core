<?php

declare(strict_types=1);

namespace Kraite\Core\Support;

/**
 * Removes credentials that travel inside URLs before a text is logged,
 * stored or sent. Accepts plain text, HTML and JSON-encoded text.
 */
final class SecretMasker
{
    private const string MASK = '[masked]';

    public static function maskUrls(string $text): string
    {
        $masked = preg_replace(
            [
                '~(reset-password\\\\?/)[^?"\'\s<>\\\\)]+~',
                '~((?:[?&;])(?:signature|sign|secret|token|access_token|listenKey|api_?key|api_?secret|passphrase)=)[^&"\'\s<>\\\\)]+~i',
                '~(/bot)\d+(?::|%3A)[A-Za-z0-9_-]+~i',
                '~(wss?:\\\\?/\\\\?/[^\s"\'<>]*?)[A-Za-z0-9]{40,}~',
            ],
            '$1'.self::MASK,
            $text,
        );

        return $masked ?? self::MASK;
    }
}
