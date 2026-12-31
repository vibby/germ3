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
        $samedis = $source->getSaturdays();

        return [] === $samedis ? null : QuarterPeriod::containing($samedis[intdiv(\count($samedis), 2)])->next();
    }

    public function alreadyGenerated(\App\Entity\Quarter $source): ?\App\Entity\Quarter
    {
        $periode = $this->nextPeriod($source);

        return null === $periode ? null : $this->quarterOf($periode);
    }

    /** Le prochain trimestre civil qui n'a pas encore de Google Sheet relié. */
    public function upcomingPeriod(?\DateTimeImmutable $aujourdhui = null): QuarterPeriod
    {
        $aujourdhui ??= new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'));
        $periode = QuarterPeriod::containing($aujourdhui->format('Y-m-d'))->next();
        while (null !== $this->quarterOf($periode)) {
            $periode = $periode->next();
        }

        return $periode;
    }

    public function quarterOf(QuarterPeriod $periode): ?\App\Entity\Quarter
    {
        // Repéré par ses dates : le nom donné à un trimestre est libre.
        $premierSamedi = $periode->saturdays()[0];
        foreach ($this->quarters->findAll() as $t) {
            if (\in_array($premierSamedi, $t->getSaturdays(), true) || $t->getLabel() === $periode->label()) {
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
        $periode = $this->nextPeriod($source) ?? throw new \RuntimeException('First synchronise this quarter: its dates are not known yet.');
        if (null !== $this->alreadyGenerated($source)) {
            throw Failure::translatable('The quarter “%trimestre%” already exists.', ['%trimestre%' => $periode->label()]);
        }

        $valeurs = $this->sheets->read($source->getSpreadsheetId());
        [$ligneDates, $colonnes] = $this->reader->findDates($valeurs);
        $premiere = min($colonnes);
        $derniere = max($colonnes);
        if ($derniere - $premiere + 1 !== \count($colonnes)) {
            throw new \RuntimeException('The Sheet’s Saturdays are not in consecutive columns: the next quarter cannot be prepared.');
        }
        $avant = \count($colonnes);
        $samedis = $periode->saturdays();
        $apres = \count($samedis);
        $nbLignes = max(\count($valeurs), $ligneDates + 1);
        $lignesDeDates = $this->dateRows($valeurs, $ligneDates, $colonnes);
        $finGrille = $this->gridEnd($valeurs, $ligneDates, max(array_keys($lignesDeDates)), $nbLignes);

        $structure = $this->sheets->structure($source->getSpreadsheetId());
        $nouveau = $this->sheets->create($periode->fileName());
        $feuille = $this->sheets->copySheet($source->getSpreadsheetId(), $structure['sheetId'], $nouveau['id']);

        $zone = fn (int $l0, int $l1, int $c0, int $c1) => [
            'sheetId' => $feuille, 'startRowIndex' => $l0, 'endRowIndex' => $l1, 'startColumnIndex' => $c0, 'endColumnIndex' => $c1,
        ];
        $requetes = [
            ['deleteSheet' => ['sheetId' => $nouveau['sheetId']]],
            ['updateSheetProperties' => ['properties' => ['sheetId' => $feuille, 'title' => $structure['titre']], 'fields' => 'title']],
        ];
        // Les fusions dans la grille (un événement sur plusieurs lignes) sont propres au trimestre.
        foreach ($structure['fusions'] as $f) {
            if ($f['startRowIndex'] > $ligneDates && $f['startRowIndex'] < $finGrille && $f['startColumnIndex'] >= $premiere) {
                $requetes[] = ['unmergeCells' => ['range' => $zone($f['startRowIndex'], $f['endRowIndex'], $f['startColumnIndex'], $f['endColumnIndex'])]];
            }
        }
        // Vide la grille sous la ligne des samedis ; la mise en forme reste.
        if ($finGrille > $ligneDates + 1) {
            $requetes[] = ['updateCells' => ['range' => $zone($ligneDates + 1, $finGrille, $premiere, $derniere + 1), 'fields' => 'userEnteredValue']];
        }
        // 13 ou 14 samedis : on ajuste le nombre de colonnes. L'ajout se fait
        // avant la dernière colonne, pour que les titres fusionnés suivent.
        if ($apres > $avant) {
            $requetes[] = ['insertDimension' => ['range' => ['sheetId' => $feuille, 'dimension' => 'COLUMNS', 'startIndex' => $derniere, 'endIndex' => $derniere + $apres - $avant], 'inheritFromBefore' => true]];
        } elseif ($apres < $avant) {
            $requetes[] = ['deleteDimension' => ['range' => ['sheetId' => $feuille, 'dimension' => 'COLUMNS', 'startIndex' => $premiere + $apres, 'endIndex' => $derniere + 1]]];
        }
        $this->sheets->update($nouveau['id'], $requetes);

        $cellules = [];
        foreach ($lignesDeDates as $ligne => $ecart) {
            foreach ($samedis as $i => $samedi) {
                $cellules[ReadGrid::letters($premiere + $i).($ligne + 1)] = GridReader::serialFromDate($samedi) + $ecart;
            }
        }
        $titre = $this->titleCell($valeurs, $ligneDates);
        if (null !== $titre) {
            $cellules[$titre] = $periode->sheetTitle();
        }
        $this->sheets->writeMany($nouveau['id'], $cellules);

        return $this->link($periode, $nouveau['id']);
    }

    /**
     * Crée un Google Sheet sans partir d'un trimestre existant, avec la mise en
     * page habituelle (voir ModeleVierge) et une grille vide.
     */
    public function generateBlank(QuarterPeriod $periode): \App\Entity\Quarter
    {
        if (null !== $this->quarterOf($periode)) {
            throw Failure::translatable('The quarter “%trimestre%” already exists.', ['%trimestre%' => $periode->label()]);
        }

        $nouveau = $this->sheets->create($periode->fileName());
        $this->sheets->update($nouveau['id'], BlankTemplate::layout($nouveau['sheetId'], $periode));
        $this->sheets->writeMany($nouveau['id'], BlankTemplate::cells($periode, $this->departments->byRow()));

        return $this->link($periode, $nouveau['id']);
    }

    private function link(QuarterPeriod $periode, string $spreadsheetId): \App\Entity\Quarter
    {
        $trimestre = new \App\Entity\Quarter($periode->label(), $spreadsheetId);
        $this->em->persist($trimestre);
        $this->em->flush();
        $this->synchronizer->pull($trimestre);

        return $trimestre;
    }

    /**
     * Les lignes de dates à recaler, avec leur écart au samedi de la colonne
     * (0 pour les samedis, 1 pour « EN SEMAINE » le dimanche, 4 pour le
     * mercredi…). Une date isolée n'en fait pas partie : elle est effacée.
     *
     * @return array<int, int> indice de ligne => écart en jours
     */
    private function dateRows(array $valeurs, int $ligneDates, array $colonnes): array
    {
        $lignes = [$ligneDates => 0];
        foreach ($valeurs as $l => $ligne) {
            if ($l <= $ligneDates) {
                continue;
            }
            $ecarts = [];
            foreach ($colonnes as $samedi => $c) {
                $v = $ligne[$c] ?? null;
                if ((\is_int($v) || \is_float($v)) && $v >= 36526 && $v <= 73051) {
                    $ecart = (int) $v - GridReader::serialFromDate($samedi);
                    if ($ecart >= -6 && $ecart <= 6) {
                        $ecarts[] = $ecart;
                    }
                }
            }
            if (\count($ecarts) >= 2) {
                $compte = array_count_values($ecarts);
                arsort($compte);
                $lignes[$l] = (int) array_key_first($compte);
            }
        }

        return $lignes;
    }

    /**
     * Le bas de page (version, réunions, coordonnées) est gardé. Il commence à
     * la première ligne vide après la dernière ligne de dates de la semaine.
     */
    private function gridEnd(array $valeurs, int $ligneDates, int $derniereLigneDeDates, int $nbLignes): int
    {
        if ($derniereLigneDeDates === $ligneDates) {
            return $nbLignes;
        }
        for ($l = $derniereLigneDeDates + 1; $l < $nbLignes; ++$l) {
            if ([] === array_filter($valeurs[$l] ?? [], fn ($v) => null !== $v && '' !== $v)) {
                return $l;
            }
        }

        return $nbLignes;
    }

    /** La cellule « PLANNING … » au-dessus des dates. */
    private function titleCell(array $valeurs, int $ligneDates): ?string
    {
        for ($l = 0; $l < $ligneDates; ++$l) {
            foreach ($valeurs[$l] ?? [] as $c => $v) {
                if (\is_string($v) && preg_match('/^\s*PLANNING\b/iu', $v)) {
                    return ReadGrid::letters($c).($l + 1);
                }
            }
        }

        return null;
    }
}
