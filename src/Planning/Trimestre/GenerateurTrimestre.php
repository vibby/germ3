<?php

namespace App\Planning\Trimestre;

use App\Entity\Trimestre;
use App\Google\SheetsClient;
use App\Langue\Echec;
use App\Planning\Grille\GrilleLue;
use App\Planning\Grille\LecteurGrille;
use App\Planning\Synchronisation\Synchroniseur;
use App\Repository\TrimestreRepository;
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
final class GenerateurTrimestre
{
    public function __construct(
        private readonly SheetsClient $sheets,
        private readonly LecteurGrille $lecteur,
        private readonly Synchroniseur $synchroniseur,
        private readonly TrimestreRepository $trimestres,
        private readonly EntityManagerInterface $em,
        private readonly Departements $departements,
    ) {
    }

    public function periodeSuivante(Trimestre $source): ?PeriodeTrimestre
    {
        $samedis = $source->getSamedis();

        return [] === $samedis ? null : PeriodeTrimestre::contenant($samedis[intdiv(\count($samedis), 2)])->suivant();
    }

    public function dejaGenere(Trimestre $source): ?Trimestre
    {
        $periode = $this->periodeSuivante($source);

        return null === $periode ? null : $this->trimestreDe($periode);
    }

    /** Le prochain trimestre civil qui n'a pas encore de Google Sheet relié. */
    public function prochainePeriode(?\DateTimeImmutable $aujourdhui = null): PeriodeTrimestre
    {
        $aujourdhui ??= new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'));
        $periode = PeriodeTrimestre::contenant($aujourdhui->format('Y-m-d'))->suivant();
        while (null !== $this->trimestreDe($periode)) {
            $periode = $periode->suivant();
        }

        return $periode;
    }

    public function trimestreDe(PeriodeTrimestre $periode): ?Trimestre
    {
        // Repéré par ses dates : le nom donné à un trimestre est libre.
        $premierSamedi = $periode->samedis()[0];
        foreach ($this->trimestres->findAll() as $t) {
            if (\in_array($premierSamedi, $t->getSamedis(), true) || $t->getLibelle() === $periode->libelle()) {
                return $t;
            }
        }

        return null;
    }

    public function generer(Trimestre $source): Trimestre
    {
        if (!$source->estRelie()) {
            throw new \RuntimeException('Ce trimestre n’est plus relié à un Google Sheet : créez le suivant en Google Sheet vierge depuis la page Trimestres.');
        }
        $periode = $this->periodeSuivante($source) ?? throw new \RuntimeException('Synchronisez d’abord ce trimestre : ses dates ne sont pas encore connues.');
        if (null !== $this->dejaGenere($source)) {
            throw Echec::traduisible('Le trimestre « %trimestre% » existe déjà.', ['%trimestre%' => $periode->libelle()]);
        }

        $valeurs = $this->sheets->lire($source->getSpreadsheetId());
        [$ligneDates, $colonnes] = $this->lecteur->trouverLesDates($valeurs);
        $premiere = min($colonnes);
        $derniere = max($colonnes);
        if ($derniere - $premiere + 1 !== \count($colonnes)) {
            throw new \RuntimeException('Les samedis du Sheet ne sont pas dans des colonnes qui se suivent : impossible de préparer le trimestre suivant.');
        }
        $avant = \count($colonnes);
        $samedis = $periode->samedis();
        $apres = \count($samedis);
        $nbLignes = max(\count($valeurs), $ligneDates + 1);
        $lignesDeDates = $this->lignesDeDates($valeurs, $ligneDates, $colonnes);
        $finGrille = $this->finDeLaGrille($valeurs, $ligneDates, max(array_keys($lignesDeDates)), $nbLignes);

        $structure = $this->sheets->structure($source->getSpreadsheetId());
        $nouveau = $this->sheets->creer($periode->nomDeFichier());
        $feuille = $this->sheets->copierFeuille($source->getSpreadsheetId(), $structure['sheetId'], $nouveau['id']);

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
        $this->sheets->modifier($nouveau['id'], $requetes);

        $cellules = [];
        foreach ($lignesDeDates as $ligne => $ecart) {
            foreach ($samedis as $i => $samedi) {
                $cellules[GrilleLue::lettres($premiere + $i).($ligne + 1)] = LecteurGrille::serieDepuisDate($samedi) + $ecart;
            }
        }
        $titre = $this->celluleDuTitre($valeurs, $ligneDates);
        if (null !== $titre) {
            $cellules[$titre] = $periode->titreDansLeSheet();
        }
        $this->sheets->ecrirePlusieurs($nouveau['id'], $cellules);

        return $this->relier($periode, $nouveau['id']);
    }

    /**
     * Crée un Google Sheet sans partir d'un trimestre existant, avec la mise en
     * page habituelle (voir ModeleVierge) et une grille vide.
     */
    public function genererVierge(PeriodeTrimestre $periode): Trimestre
    {
        if (null !== $this->trimestreDe($periode)) {
            throw Echec::traduisible('Le trimestre « %trimestre% » existe déjà.', ['%trimestre%' => $periode->libelle()]);
        }

        $nouveau = $this->sheets->creer($periode->nomDeFichier());
        $this->sheets->modifier($nouveau['id'], ModeleVierge::miseEnPage($nouveau['sheetId'], $periode));
        $this->sheets->ecrirePlusieurs($nouveau['id'], ModeleVierge::cellules($periode, $this->departements->parLigne()));

        return $this->relier($periode, $nouveau['id']);
    }

    private function relier(PeriodeTrimestre $periode, string $spreadsheetId): Trimestre
    {
        $trimestre = new Trimestre($periode->libelle(), $spreadsheetId);
        $this->em->persist($trimestre);
        $this->em->flush();
        $this->synchroniseur->tirer($trimestre);

        return $trimestre;
    }

    /**
     * Les lignes de dates à recaler, avec leur écart au samedi de la colonne
     * (0 pour les samedis, 1 pour « EN SEMAINE » le dimanche, 4 pour le
     * mercredi…). Une date isolée n'en fait pas partie : elle est effacée.
     *
     * @return array<int, int> indice de ligne => écart en jours
     */
    private function lignesDeDates(array $valeurs, int $ligneDates, array $colonnes): array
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
                    $ecart = (int) $v - LecteurGrille::serieDepuisDate($samedi);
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
    private function finDeLaGrille(array $valeurs, int $ligneDates, int $derniereLigneDeDates, int $nbLignes): int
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
    private function celluleDuTitre(array $valeurs, int $ligneDates): ?string
    {
        for ($l = 0; $l < $ligneDates; ++$l) {
            foreach ($valeurs[$l] ?? [] as $c => $v) {
                if (\is_string($v) && preg_match('/^\s*PLANNING\b/iu', $v)) {
                    return GrilleLue::lettres($c).($l + 1);
                }
            }
        }

        return null;
    }
}
