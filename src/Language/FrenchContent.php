<?php

namespace App\Language;

use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The assistant's messages (WhatsApp templates approved by Meta in French, their buttons, e-mails) are French
 * content, not translation keys. To show one in another language (the home page demo), find the key whose
 * French translation is that text.
 */
final class FrenchContent
{
    /** @var array<string, string>|null French text → key */
    private static ?array $keys = null;

    public static function key(TranslatorInterface $traducteur, string $francais): string
    {
        if (null === self::$keys) {
            self::$keys = $traducteur instanceof TranslatorBagInterface
                ? array_flip($traducteur->getCatalogue('fr')->all('messages'))
                : [];
        }

        return self::$keys[$francais] ?? $francais;
    }

    public static function translate(TranslatorInterface $traducteur, string $francais, array $valeurs = []): string
    {
        return $traducteur->trans(self::key($traducteur, $francais), $valeurs);
    }
}
