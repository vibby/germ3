<?php

namespace App\Langue;

use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The assistant's messages (WhatsApp templates approved by Meta in French, their buttons, e-mails) are French
 * content, not translation keys. To show one in another language (the home page demo), find the key whose
 * French translation is that text.
 */
final class ContenuFrancais
{
    /** @var array<string, string>|null French text → key */
    private static ?array $cles = null;

    public static function cle(TranslatorInterface $traducteur, string $francais): string
    {
        if (null === self::$cles) {
            self::$cles = $traducteur instanceof TranslatorBagInterface
                ? array_flip($traducteur->getCatalogue('fr')->all('messages'))
                : [];
        }

        return self::$cles[$francais] ?? $francais;
    }

    public static function traduire(TranslatorInterface $traducteur, string $francais, array $valeurs = []): string
    {
        return $traducteur->trans(self::cle($traducteur, $francais), $valeurs);
    }
}
