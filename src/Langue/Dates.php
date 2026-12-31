<?php

namespace App\Langue;

/**
 * Les dates écrites en toutes lettres, dans une langue de l'interface. En français, le format de germ (« samedi
 * 2 janv. », « 1er mai 2027 ») ; ailleurs, celui de la langue, d'après intl.
 */
final class Dates
{
    /** « samedi 2 janv. », « Saturday 2 Jan », « Samstag, 2. Jan. » */
    public static function jour(string $date, string $langue): string
    {
        return self::format($date, $langue, 'EEEEdMMM');
    }

    /** « 2 janvier 2027 », « 2 January 2027 » */
    public static function complete(string $date, string $langue): string
    {
        return self::format($date, $langue, 'dMMMMy');
    }

    private static function format(string $date, string $langue, string $squelette): string
    {
        // L'anglais britannique : le jour avant le mois, comme en Europe.
        $locale = 'en' === $langue ? 'en_GB' : $langue;
        $formateur = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'Europe/Paris', null, (new \IntlDatePatternGenerator($locale))->getBestPattern($squelette));

        return (string) $formateur->format(new \DateTimeImmutable($date.' 12:00', new \DateTimeZone('Europe/Paris')));
    }
}
