<?php

namespace App\Language;

/**
 * Les dates écrites en toutes lettres, dans une langue de l'interface. En français, le format de germ (« samedi
 * 2 janv. », « 1er mai 2027 ») ; ailleurs, celui de la langue, d'après intl.
 */
final class Dates
{
    /** « samedi 2 janv. », « Saturday 2 Jan », « Samstag, 2. Jan. » */
    public static function day(string $date, string $language): string
    {
        return self::format($date, $language, 'EEEEdMMM');
    }

    /** « 2 janvier 2027 », « 2 January 2027 » */
    public static function full(string $date, string $language): string
    {
        return self::format($date, $language, 'dMMMMy');
    }

    private static function format(string $date, string $language, string $skeleton): string
    {
        // L'anglais britannique : le jour avant le mois, comme en Europe.
        $locale = 'en' === $language ? 'en_GB' : $language;
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'Europe/Paris', null, (new \IntlDatePatternGenerator($locale))->getBestPattern($skeleton));

        return (string) $formatter->format(new \DateTimeImmutable($date.' 12:00', new \DateTimeZone('Europe/Paris')));
    }
}
