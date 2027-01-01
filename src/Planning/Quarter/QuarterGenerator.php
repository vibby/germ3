<?php

namespace App\Planning\Quarter;

use App\Entity\Quarter;
use App\Google\SheetsClient;
use App\Language\Failure;
use App\Planning\Grid\GridReader;
use App\Planning\Grid\ReadGrid;
use App\Planning\Sync\Synchronizer;
use App\Repository\QuarterRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Prepares the next quarter's Google Sheet from a quarter's one: same layout,
 * same coordinators (column A) and same labels (column B), new dates, empty
 * grid.
 *
 * Uses only the Sheets API: the new file is created at the root of the
 * connected account's Drive and is shared with nobody.
 *
 * Can also create a blank Sheet, without a starting quarter.
 */
final class QuarterGenerator
{
    public function __construct(
        private readonly SheetsClient $sheets,
        private readonly GridReader $reader,
        private readonly Synchronizer $synchronizer,
        private readonly QuarterRepository $quarters,
        private readonly EntityManagerInterface $em,
        private readonly Departments $departments,
    ) {
    }

    public function nextPeriod(Quarter $source): ?QuarterPeriod
    {
        $saturdays = $source->getSaturdays();

        return [] === $saturdays ? null : QuarterPeriod::containing($saturdays[intdiv(\count($saturdays), 2)])->next();
    }

    public function alreadyGenerated(Quarter $source): ?Quarter
    {
        $period = $this->nextPeriod($source);

        return null === $period ? null : $this->quarterOf($period);
    }

    /** The next calendar quarter that has no Google Sheet linked yet. */
    public function upcomingPeriod(?\DateTimeImmutable $today = null): QuarterPeriod
    {
        $today ??= new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'));
        $period = QuarterPeriod::containing($today->format('Y-m-d'))->next();
        while (null !== $this->quarterOf($period)) {
            $period = $period->next();
        }

        return $period;
    }

    public function quarterOf(QuarterPeriod $period): ?Quarter
    {
        // Found by its dates: the name given to a quarter is free.
        $firstSaturday = $period->saturdays()[0];
        foreach ($this->quarters->findAll() as $t) {
            if (\in_array($firstSaturday, $t->getSaturdays(), true) || $t->getLabel() === $period->label()) {
                return $t;
            }
        }

        return null;
    }

    public function generate(Quarter $source): Quarter
    {
        if (!$source->isLinked()) {
            throw new \RuntimeException('This quarter is no longer linked to a Google Sheet: create the next one as a blank Google Sheet from the Quarters page.');
        }
        $period = $this->nextPeriod($source) ?? throw new \RuntimeException('First synchronise this quarter: its dates are not known yet.');
        if (null !== $this->alreadyGenerated($source)) {
            throw Failure::translatable('The quarter “%quarter%” already exists.', ['%quarter%' => $period->label()]);
        }

        $values = $this->sheets->read($source->getSpreadsheetId());
        [$dateRow, $columns] = $this->reader->findDates($values);
        $firstOne = min($columns);
        $last = max($columns);
        if ($last - $firstOne + 1 !== \count($columns)) {
            throw new \RuntimeException('The Sheet’s Saturdays are not in consecutive columns: the next quarter cannot be prepared.');
        }
        $before = \count($columns);
        $saturdays = $period->saturdays();
        $after = \count($saturdays);
        $rowCount = max(\count($values), $dateRow + 1);
        $dateRows = $this->dateRows($values, $dateRow, $columns);
        $gridEnd = $this->gridEnd($values, $dateRow, max(array_keys($dateRows)), $rowCount);

        $structure = $this->sheets->structure($source->getSpreadsheetId());
        $new = $this->sheets->create($period->fileName());
        $sheet = $this->sheets->copySheet($source->getSpreadsheetId(), $structure['sheetId'], $new['id']);

        $zone = fn (int $l0, int $l1, int $c0, int $c1) => [
            'sheetId' => $sheet, 'startRowIndex' => $l0, 'endRowIndex' => $l1, 'startColumnIndex' => $c0, 'endColumnIndex' => $c1,
        ];
        $requests = [
            ['deleteSheet' => ['sheetId' => $new['sheetId']]],
            ['updateSheetProperties' => ['properties' => ['sheetId' => $sheet, 'title' => $structure['title']], 'fields' => 'title']],
        ];
        // Merges in the grid (an event over several rows) belong to the quarter.
        foreach ($structure['merges'] as $f) {
            if ($f['startRowIndex'] > $dateRow && $f['startRowIndex'] < $gridEnd && $f['startColumnIndex'] >= $firstOne) {
                $requests[] = ['unmergeCells' => ['range' => $zone($f['startRowIndex'], $f['endRowIndex'], $f['startColumnIndex'], $f['endColumnIndex'])]];
            }
        }
        // Empties the grid below the Saturdays' row; the formatting stays.
        if ($gridEnd > $dateRow + 1) {
            $requests[] = ['updateCells' => ['range' => $zone($dateRow + 1, $gridEnd, $firstOne, $last + 1), 'fields' => 'userEnteredValue']];
        }
        // 13 or 14 Saturdays: the number of columns is adjusted. Columns are added
        // before the last column, so that merged titles follow.
        if ($after > $before) {
            $requests[] = ['insertDimension' => ['range' => ['sheetId' => $sheet, 'dimension' => 'COLUMNS', 'startIndex' => $last, 'endIndex' => $last + $after - $before], 'inheritFromBefore' => true]];
        } elseif ($after < $before) {
            $requests[] = ['deleteDimension' => ['range' => ['sheetId' => $sheet, 'dimension' => 'COLUMNS', 'startIndex' => $firstOne + $after, 'endIndex' => $last + 1]]];
        }
        $this->sheets->update($new['id'], $requests);

        $cells = [];
        foreach ($dateRows as $row => $gap) {
            foreach ($saturdays as $i => $saturday) {
                $cells[ReadGrid::letters($firstOne + $i).($row + 1)] = GridReader::serialFromDate($saturday) + $gap;
            }
        }
        $title = $this->titleCell($values, $dateRow);
        if (null !== $title) {
            $cells[$title] = $period->sheetTitle();
        }
        $this->sheets->writeMany($new['id'], $cells);

        return $this->link($period, $new['id']);
    }

    /**
     * Creates a Google Sheet without starting from an existing quarter, with
     * the usual layout (see BlankTemplate) and an empty grid.
     */
    public function generateBlank(QuarterPeriod $period): Quarter
    {
        if (null !== $this->quarterOf($period)) {
            throw Failure::translatable('The quarter “%quarter%” already exists.', ['%quarter%' => $period->label()]);
        }

        $new = $this->sheets->create($period->fileName());
        $this->sheets->update($new['id'], BlankTemplate::layout($new['sheetId'], $period));
        $this->sheets->writeMany($new['id'], BlankTemplate::cells($period, $this->departments->byRow()));

        return $this->link($period, $new['id']);
    }

    private function link(QuarterPeriod $period, string $spreadsheetId): Quarter
    {
        $quarter = new Quarter($period->label(), $spreadsheetId);
        $this->em->persist($quarter);
        $this->em->flush();
        $this->synchronizer->pull($quarter);

        return $quarter;
    }

    /**
     * The date rows to realign, with their gap to the column's Saturday (0
     * for Saturdays, 1 for "EN SEMAINE" on Sunday, 4 for Wednesday…). An
     * isolated date is not one of them: it is erased.
     *
     * @param list<list<mixed>>  $values
     * @param array<string, int> $columns date => column index
     *
     * @return non-empty-array<int, int> row index => gap in days
     */
    private function dateRows(array $values, int $dateRow, array $columns): array
    {
        $rows = [$dateRow => 0];
        foreach ($values as $l => $row) {
            if ($l <= $dateRow) {
                continue;
            }
            $gaps = [];
            foreach ($columns as $saturday => $c) {
                $v = $row[$c] ?? null;
                if ((\is_int($v) || \is_float($v)) && $v >= 36526 && $v <= 73051) {
                    $gap = (int) $v - GridReader::serialFromDate($saturday);
                    if ($gap >= -6 && $gap <= 6) {
                        $gaps[] = $gap;
                    }
                }
            }
            if (\count($gaps) >= 2) {
                $tally = array_count_values($gaps);
                arsort($tally);
                $rows[$l] = (int) array_key_first($tally);
            }
        }

        return $rows;
    }

    /**
     * The footer (version, meetings, contact details) is kept. It starts at
     * the first empty row after the week's last row of dates.
     *
     * @param list<list<mixed>> $values
     */
    private function gridEnd(array $values, int $dateRow, int $lastDateRow, int $rowCount): int
    {
        if ($lastDateRow === $dateRow) {
            return $rowCount;
        }
        for ($l = $lastDateRow + 1; $l < $rowCount; ++$l) {
            if ([] === array_filter($values[$l] ?? [], fn ($v) => null !== $v && '' !== $v)) {
                return $l;
            }
        }

        return $rowCount;
    }

    /**
     * The "PLANNING …" cell above the dates.
     *
     * @param list<list<mixed>> $values
     */
    private function titleCell(array $values, int $dateRow): ?string
    {
        for ($l = 0; $l < $dateRow; ++$l) {
            foreach ($values[$l] ?? [] as $c => $v) {
                if (\is_string($v) && preg_match('/^\s*PLANNING\b/iu', $v)) {
                    return ReadGrid::letters($c).($l + 1);
                }
            }
        }

        return null;
    }
}
