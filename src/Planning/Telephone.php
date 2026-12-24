<?php

namespace App\Planning;

/** Numéros de téléphone, gardés au format international (« +33639980001 ») qu'utilise WhatsApp. */
final class Telephone
{
    /** Sans indicatif, un numéro est français. Null si ce n'est pas un numéro valable. */
    public static function normaliser(string $saisie): ?string
    {
        $numero = (string) preg_replace('/\(0\)|[\s.\-\/()\x{00A0}\x{202F}]/u', '', trim($saisie));
        $numero = (string) preg_replace('/^00/', '+', $numero);
        $numero = (string) preg_replace('/^0(?=[1-9]\d{8}$)/', '+33', $numero);
        // « +33 06… » : le zéro est en trop.
        $numero = (string) preg_replace('/^\+330(?=[1-9]\d{8}$)/', '+33', $numero);
        if (str_starts_with($numero, '+33') && !preg_match('/^\+33[1-9]\d{8}$/', $numero)) {
            return null;
        }

        return preg_match('/^\+[1-9]\d{7,14}$/', $numero) ? $numero : null;
    }

    /** « 06 39 98 00 01 » pour la France, le format international sinon. */
    public static function lisible(string $numero): string
    {
        return preg_match('/^\+33(\d)(\d{2})(\d{2})(\d{2})(\d{2})$/', $numero, $m)
            ? '0'.implode(' ', \array_slice($m, 1))
            : $numero;
    }
}
