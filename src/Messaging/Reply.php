<?php

namespace App\Messaging;

/** The answers an e-mail link can carry, like the buttons of WhatsApp messages. */
final class Reply
{
    public const CONFIRMED = 'confirme';
    public const NO_LONGER_AVAILABLE = 'indisponible';
    public const ALL_GOOD = 'tout-est-bon';
    public const REPLACES = 'remplace';

    public const ALL = [self::CONFIRMED, self::NO_LONGER_AVAILABLE, self::ALL_GOOD, self::REPLACES];

    /** "r:token:response", sent back by Telegram when the button is pressed. */
    public static function buttonPayload(string $token, string $response): string
    {
        return 'r:'.$token.':'.$response;
    }

    /** @return array{string, string}|null a button's token and answer */
    public static function readButton(string $data): ?array
    {
        return 1 === preg_match('/^r:([A-Za-z0-9_-]+):([a-z-]+)$/', $data, $m) && \in_array($m[2], self::ALL, true) ? [$m[1], $m[2]] : null;
    }

    public static function label(string $response): string
    {
        return match ($response) {
            self::CONFIRMED => \App\Whatsapp\Replies::BUTTON_YES,
            self::NO_LONGER_AVAILABLE => \App\Whatsapp\Replies::BUTTON_NO,
            self::ALL_GOOD => \App\Planning\Cycle\SabbathMessages::BUTTON_YES,
            self::REPLACES => \App\Whatsapp\Replacements::BUTTON_YES,
            default => throw new \InvalidArgumentException(sprintf('Unknown answer “%s”.', $response)),
        };
    }
}
