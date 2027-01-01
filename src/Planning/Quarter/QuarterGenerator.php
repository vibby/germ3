<?php

namespace App\Planning\Quarter;

use App\Entity\Quarter;
use App\Google\SheetsClient;
use App\Language\Failure;
use App\Planning\Grid\ReadGrid;
use App\Planning\Grid\GridReader;
use App\Planning\Sync\Synchronizer;
use App\Repository\QuarterRepository;
use Doctrine\ORM\EntityManagerInterface;

use function Symfony\Component\Translation\t;

/**
 * Prépare le Google Sheet du trimestre suivant à partir de celui d'un
 * trimestre : même mise en page, mêmes responsables (colonne A) et mêmes
 * libellés (colonne B), nouvelles dates, grille vide.
 *
 * N'utilise que l'API Sheets : le nouveau fichier est créé à la racine du
 * Drive du compte connecté et n'est partagé avec personne.
 *
 * Peut aussi créer un Sheet vierge, sans trimestre de départ.
 */
final class QuarterGenerator
{
    public function __construct(
        private readonly SheetsClient $sheets,
        private readonly GridReader $reader,
        private readonly Synchronizer $synchronizer,
        private readonly \App\Repository\QuarterRepository $quarters,
        private readonly EntityManagerInterface $em,
        private readonly Departments $departments,
    ) {
    }

    public function nextPeriod(\App\Entity\Quarter $source): ?QuarterPeriod
    {
        $saturdays = $source->getSaturdays();

        return [] === $saturdays ? null : QuarterPeriod::containing($saturdays[intdiv(\count($saturdays), 2)])->next();
    }

    public function alreadyGenerated(\App\Entity\Quarter $source): ?\App\Entity\Quarter
    {
        $period = $this->nextPeriod($source);

        return null === $period ? null : $this->quarterOf($period);
    }

    /** Le prochain trimestre civil qui n'a pas encore de Google Sheet relié. */
    public function upcomingPeriod(?\DateTimeImmutable $today = null): QuarterPeriod
    {
        $today ??= new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'));
        $period = QuarterPeriod::containing($today->format('Y-m-d'))->next();
        while (null !== $this->quarterOf($period)) {
            $period = $period->next();
        }

        return $period;
    }

    public function quarterOf(QuarterPeriod $period): ?\App\Entity\Quarter
    {
        // Repéré par ses dates : le nom donné à un trimestre est libre.
        $firstSaturday = $period->saturdays()[0];
        foreach ($this->quarters->findAll() as $t) {
            if (\in_array($firstSaturday, $t->getSaturdays(), true) || $t->getLabel() === $period->label()) {
                return $t;
            }
        }

        return null;
    }

    public function generate(\App\Entity\Quarter $source): \App\Entity\Quarter
    {
        if (!$source->isLinked()) {
            throw new \RuntimeException('This quarter is no longer linked to a Google Sheet: create the next one as a blank Google Sheet from the Quarters page.');
        }
        $period = $this->nextPeriod($source) ?? throw new \RuntimeException('First synchronise this quarter: its dates are not known yet.');
        if (null !== $this->alreadyGenerated($source)) {
            throw Failure::translatable('The quarter “%trimestre%” already exists.', ['%trimestre%' => $period->label()]);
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
        // Les fusions dans la grille (un événement sur plusieurs lignes) sont propres au trimestre.
        foreach ($structure['fusions'] as $f) {
            if ($f['startRowIndex'] > $dateRow && $f['startRowIndex'] < $gridEnd && $f['startColumnIndex'] >= $firstOne) {
                $requests[] = ['unmergeCells' => ['range' => $zone($f['startRowIndex'], $f['endRowIndex'], $f['startColumnIndex'], $f['endColumnIndex'])]];
            }
        }
        // Vide la grille sous la ligne des samedis ; la mise en forme reste.
        if ($gridEnd > $dateRow + 1) {
            $requests[] = ['updateCells' => ['range' => $zone($dateRow + 1, $gridEnd, $firstOne, $last + 1), 'fields' => 'userEnteredValue']];
        }
        // 13 ou 14 samedis : on ajuste le nombre de colonnes. L'ajout se fait
        // avant la dernière colonne, pour que les titres fusionnés suivent.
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
     * Crée un Google Sheet sans partir d'un trimestre existant, avec la mise en
     * page habituelle (voir ModeleVierge) et une grille vide.
     */
    public function generateBlank(QuarterPeriod $period): \App\Entity\Quarter
    {
        if (null !== $this->quarterOf($period)) {
            throw Failure::translatable('The quarter “%trimestre%” already exists.', ['%trimestre%' => $period->label()]);
        }

        $new = $this->sheets->create($period->fileName());
        $this->sheets->update($new['id'], BlankTemplate::layout($new['sheetId'], $period));
        $this->sheets->writeMany($new['id'], BlankTemplate::cells($period, $this->departments->byRow()));

        return $this->link($period, $new['id']);
    }

    private function link(QuarterPeriod $period, string $spreadsheetId): \App\Entity\Quarter
    {
        $quarter = new \App\Entity\Quarter($period->label(), $spreadsheetId);
        $this->em->persist($quarter);
        $this->em->flush();
        $this->synchronizer->pull($quarter);

        return $quarter;
    }

    /**
     * Les lignes de dates à recaler, avec leur écart au samedi de la colonne
     * (0 pour les samedis, 1 pour « EN SEMAINE » le dimanche, 4 pour le
     * mercredi…). Une date isolée n'en fait pas partie : elle est effacée.
     *
     * @return array<int, int> indice de ligne => écart en jours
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
     * Le bas de page (version, réunions, coordonnées) est gardé. Il commence à
     * la première ligne vide après la dernière ligne de dates de la semaine.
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

    /** La cellule « PLANNING … » au-dessus des dates. */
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
