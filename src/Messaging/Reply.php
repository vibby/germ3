<?php

namespace App\Messaging;

/** Les réponses qu'un lien d'e-mail peut porter, comme les boutons des messages WhatsApp. */
final class Reply
{
    public const CONFIRMED = 'confirme';
    public const NO_LONGER_AVAILABLE = 'indisponible';
    public const ALL_GOOD = 'tout-est-bon';
    public const REPLACES = 'remplace';

    public const ALL = [self::CONFIRMED, self::NO_LONGER_AVAILABLE, self::ALL_GOOD, self::REPLACES];

    /** « r:jeton:reponse », renvoyé par Telegram quand on appuie sur le bouton. */
    public static function buttonPayload(string $jeton, string $reponse): string
    {
        return 'r:'.$jeton.':'.$reponse;
    }

    /** @return array{string, string}|null le jeton et la réponse d'un bouton */
    public static function readButton(string $donnees): ?array
    {
        return 1 === preg_match('/^r:([A-Za-z0-9_-]+):([a-z-]+)$/', $donnees, $m) && \in_array($m[2], self::ALL, true) ? [$m[1], $m[2]] : null;
    }

    public static function label(string $reponse): string
    {
        return match ($reponse) {
            self::CONFIRMED => \App\Whatsapp\Replies::BUTTON_YES,
            self::NO_LONGER_AVAILABLE => \App\Whatsapp\Replies::BUTTON_NO,
            self::ALL_GOOD => \App\Planning\Cycle\SabbathMessages::BUTTON_YES,
            self::REPLACES => \App\Whatsapp\Replacements::BUTTON_YES,
        };
    }
}
