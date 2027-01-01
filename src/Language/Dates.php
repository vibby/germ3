<?php

namespace App\Language;

/**
 * Dates written out in words, in an interface language. In French, germ's format ("samedi 2 janv.",
 * "1er mai 2027"); elsewhere, the language's own, from intl.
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
        // British English: the day before the month, as in Europe.
        $locale = 'en' === $language ? 'en_GB' : $language;
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'Europe/Paris', null, (new \IntlDatePatternGenerator($locale))->getBestPattern($skeleton) ?: null);

        return (string) $formatter->format(new \DateTimeImmutable($date.' 12:00', new \DateTimeZone('Europe/Paris')));
    }
}
