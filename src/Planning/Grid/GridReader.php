<?php

namespace App\Planning\Grid;

use App\Entity\Duty;
use App\Entity\Event;
use App\Support\Values;

/**
 * Reads the grid of a quarterly Sheet: one Saturday per column, one position
 * per row, the position's label in column B.
 *
 * Rows are found by their label and columns by their date, never by their
 * position: a coordinator can insert a row or a column without breaking
 * anything.
 */
final class GridReader
{
    /**
     * Row that closes the "Saturday morning service" part, even with no event
     * for the section that follows: programmes (communion…) are read above it.
     */
    private const SERVICE_END = '/^(SABBAT APRES-MIDI|EN SEMAINE)/';

    private const PROGRAMS = [
        'sainte_cene' => '/COMMUNION|SAINTE CENE/',
        'retraite' => '/RETRAITE/',
    ];

    /**
     * @param list<list<mixed>> $values the Sheet's rows, as the API returns them
     *                                  (valueRenderOption=UNFORMATTED_VALUE, dates as serial numbers)
     * @param list<Duty>        $duties positions whose row is read
     */
    public function read(array $values, array $duties): ReadGrid
    {
        [$dateRow, $columns] = $this->findDates($values);

        /** @var array<int, Event> $events */
        $events = [];
        foreach ($duties as $duty) {
            $events[spl_object_id($duty->getEvent())] = $duty->getEvent();
        }

        $rows = [];
        $worshipRows = [];
        // The current section: null at the top of the Sheet, then the event whose row
        // opens the section, or false after the end of the service in an unknown section.
        $section = null;
        for ($l = $dateRow + 1, $n = \count($values); $l < $n; ++$l) {
            $label = $values[$l][1] ?? null;
            if (!\is_string($label) || '' === trim($label)) {
                continue;
            }
            $normalized = Text::label($label);
            $opens = array_values(array_filter($events, fn (Event $e) => $e->opensItsSection($normalized)));
            if ([] !== $opens) {
                $section = $opens[0];
            } elseif (null === $section && 1 === preg_match(self::SERVICE_END, $normalized)) {
                $section = false;
            }
            if (null === $section) {
                $worshipRows[] = $l;
            }
            foreach ($duties as $duty) {
                $inItsSection = null === $duty->getEvent()->getSection()
                    ? null === $section
                    : $section instanceof Event && $section->sameSectionAs($duty->getEvent());
                if ($inItsSection && $duty->matches($normalized)) {
                    // "EN SEMAINE", "MERCREDI" block: the label's row carries the event's
                    // dates, the names are on the row below.
                    $rows[$duty->getKey()] ??= $this->hasDates($values[$l], $columns) ? $l + 1 : $l;
                }
            }
        }

        $cells = [];
        foreach ($rows as $key => $l) {
            foreach ($columns as $date => $c) {
                $cells[$key][$date] = Values::string($values, $l, $c);
            }
        }

        $programmes = [];
        foreach ($worshipRows as $l) {
            foreach ($columns as $date => $c) {
                $value = $values[$l][$c] ?? null;
                if (!\is_string($value)) {
                    continue;
                }
                foreach (self::PROGRAMS as $programme => $reason) {
                    if (preg_match($reason, Text::label($value)) && !\in_array($programme, $programmes[$date] ?? [], true)) {
                        $programmes[$date][] = $programme;
                    }
                }
            }
        }
        ksort($programmes);

        return new ReadGrid($columns, $rows, $cells, $programmes);
    }

    /**
     * @param list<mixed>        $row
     * @param array<string, int> $columns
     */
    private function hasDates(array $row, array $columns): bool
    {
        $dates = 0;
        foreach ($columns as $c) {
            $value = $row[$c] ?? null;
            $dates += (\is_int($value) || \is_float($value)) && $value >= 36526 && $value <= 73051 ? 1 : 0;
        }

        return $dates >= 2;
    }

    /**
     * The first row that holds dates: the Saturdays' row.
     *
     * @param list<list<mixed>> $values
     *
     * @return array{int, non-empty-array<string, int>} row index, date => column index (at least two)
     */
    public function findDates(array $values): array
    {
        foreach ($values as $l => $row) {
            $dates = [];
            foreach ($row as $c => $value) {
                // Between 2000 and 2100: a date as a serial number.
                if ((\is_int($value) || \is_float($value)) && $value >= 36526 && $value <= 73051) {
                    $dates[self::dateFromSerial($value)] = $c;
                }
            }
            if (\count($dates) >= 2) {
                return [$l, $dates];
            }
        }

        throw new \RuntimeException('No row of dates found in the Sheet.');
    }

    public static function serialFromDate(string $date): int
    {
        return (int) (new \DateTimeImmutable('1899-12-30'))->diff(new \DateTimeImmutable($date))->days;
    }

    public static function dateFromSerial(int|float $serial): string
    {
        return (new \DateTimeImmutable('1899-12-30'))->modify(sprintf('+%d days', (int) $serial))->format('Y-m-d');
    }
}
