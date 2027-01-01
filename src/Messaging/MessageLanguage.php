<?php

namespace App\Messaging;

use App\Planning\Quarter\QuarterPeriod;
use App\Planning\Sync\Synchronizer;

/**
 * The language of a message sent to a person: theirs. Dates and quarters are written in it; the
 * positions, names and other data of the schedule stay as they are.
 */
final class MessageLanguage
{
    /** germ's language => the code Meta gives the template's version (European Portuguese, as translated). */
    public const META = ['fr' => 'fr', 'en' => 'en', 'de' => 'de', 'es' => 'es', 'pt' => 'pt_PT'];

    private const AND = ['fr' => 'et', 'en' => 'and', 'de' => 'und', 'es' => 'y', 'pt' => 'e'];

    public static function meta(string $language): string
    {
        return self::META[$language] ?? self::META['fr'];
    }

    /**
     * The languages to try on WhatsApp, in order: the person's, then English, then French. Until Meta
     * has approved the version in their language, the message goes in one it has.
     *
     * @return list<string>
     */
    public static function whatsappOrder(string $language): array
    {
        return array_values(array_unique([$language, 'en', 'fr']));
    }

    /**
     * « sonorisation et vidéo », « sonorisation and vidéo ».
     *
     * @param array<string> $items
     */
    public static function list(array $items, string $language): string
    {
        return implode(' '.(self::AND[$language] ?? self::AND['fr']).' ', $items);
    }

    /** « samedi 2 janv. », « Saturday 2 Jan » */
    public static function day(string $date, string $language): string
    {
        return Synchronizer::readableDate($date, $language);
    }

    /** « janvier – mars 2027 », « January – March 2027 » */
    public static function quarter(QuarterPeriod $period, string $language): string
    {
        return $period->labelIn($language);
    }
}
