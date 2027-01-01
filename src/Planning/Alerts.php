<?php

namespace App\Planning;

use App\Entity\Alert;
use App\Messaging\MessageLanguage;
use App\Planning\Quarter\QuarterPeriod;
use App\Support\Values;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The points a coordinator must look at, written in the language of whoever reads them: an alert keeps
 * its English key and its values, and a date, a list or a quarter is written in the reader's language.
 * Its French text is kept too, for the logs and the alerts of before.
 */
final class Alerts
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /** @param array<string, mixed> $values strings, or the values below */
    public function add(?\App\Entity\Quarter $quarter, string $key, array $values = [], ?\App\Entity\Duty $duty = null): Alert
    {
        $alert = new Alert($quarter, $this->text($key, $values, 'fr'), $duty, $key, $values);
        $this->em->persist($alert);

        return $alert;
    }

    public function of(Alert $alert, string $language): string
    {
        return null === $alert->getKey() ? $alert->getMessage() : $this->text($alert->getKey(), $alert->getValues(), $language);
    }

    /** @param array<string, mixed> $values */
    public function text(string $key, array $values, string $language): string
    {
        return $this->translator->trans($key, array_map(fn (mixed $v): string => $this->value($v, $language), $values), null, $language);
    }

    /** A step's summary: its sentences, one after the other; null: the translator's language (the page's). */
    public function summary(Cycle\Summary $summary, ?string $language = null): string
    {
        return implode(' ', array_map(fn (array $s): string => $this->value($s, $language ?? $this->translator->getLocale()), $summary->sentences));
    }

    /**
     * "samedi 2 janv.", "Saturday, 2 Jan".
     *
     * @return array{day: string}
     */
    public static function day(string $date): array
    {
        return ['day' => $date];
    }

    /**
     * Joined with "et", "and"… or, with a separator, with it (";" is written " ; " in French).
     *
     * @param list<mixed> $items
     *
     * @return array{list: list<mixed>, separator: ?string}
     */
    public static function list(array $items, ?string $separator = null): array
    {
        return ['list' => $items, 'separator' => $separator];
    }

    /**
     * A language's name in the reader's language: "allemand", "German".
     *
     * @return array{language: string}
     */
    public static function language(string $code): array
    {
        return ['language' => $code];
    }

    /**
     * "janvier – mars 2027".
     *
     * @return array{quarter: array{int, int}}
     */
    public static function quarter(QuarterPeriod $period): array
    {
        return ['quarter' => [$period->year, $period->number]];
    }

    /**
     * A part of the sentence that is itself translated.
     *
     * @param array<string, mixed> $values
     *
     * @return array{trans: string, values: array<string, mixed>}
     */
    public static function trans(string $key, array $values = []): array
    {
        return ['trans' => $key, 'values' => $values];
    }

    private function value(mixed $value, string $language): string
    {
        if (!\is_array($value)) {
            return Values::string([$value], 0);
        }
        if (isset($value['day'])) {
            return MessageLanguage::day(Values::string($value, 'day'), $language);
        }
        if (isset($value['language'])) {
            return \Locale::getDisplayLanguage(Values::string($value, 'language'), $language);
        }
        if (isset($value['quarter'])) {
            return MessageLanguage::quarter(new QuarterPeriod(Values::int($value, 'quarter', 0), Values::int($value, 'quarter', 1)), $language);
        }
        if (isset($value['trans'])) {
            return $this->text(Values::string($value, 'trans'), Values::map($value, 'values'), $language);
        }
        if (isset($value['list'])) {
            $items = array_map(fn (mixed $v): string => $this->value($v, $language), Values::list($value, 'list'));
            $separator = Values::nullableString($value, 'separator');
            if (null === $separator) {
                return MessageLanguage::list($items, $language);
            }

            return implode(';' === $separator && 'fr' === $language ? ' ; ' : $separator.' ', $items);
        }

        return '';
    }
}
