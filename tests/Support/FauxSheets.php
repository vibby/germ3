<?php

namespace App\Tests\Support;

use App\Google\SheetsClient;
use App\Planning\Grille\GrilleLue;

/** Un Google Sheet en mémoire, avec des prénoms inventés. */
final class FauxSheets implements SheetsClient
{
    /** Message d'erreur renvoyé par creer(), pour simuler une panne de Google. */
    public ?string $panne = null;

    /** @var array<string, list<list<mixed>>> */
    public array $fichiers = [];

    /** @var list<array{string, string, string}> */
    public array $ecritures = [];

    public function lire(string $spreadsheetId): array
    {
        return $this->fichiers[$spreadsheetId] ?? throw new \RuntimeException('Sheet inconnu');
    }

    public function ecrire(string $spreadsheetId, string $a1, string $valeur): void
    {
        $this->ecritures[] = [$spreadsheetId, $a1, $valeur];
        preg_match('/^([A-Z]+)(\d+)$/', $a1, $m);
        $colonne = 0;
        foreach (str_split($m[1]) as $lettre) {
            $colonne = $colonne * 26 + \ord($lettre) - 64;
        }
        $this->fichiers[$spreadsheetId][(int) $m[2] - 1][$colonne - 1] = $valeur;
    }

    /** @var array<string, list<array<string, int>>> cellules fusionnées par fichier */
    public array $fusions = [];

    /** @var array<string, string> nom de fichier par identifiant */
    public array $noms = [];

    /** @var list<array<string, mixed>> */
    public array $requetes = [];

    private int $suivant = 0;

    public function ecrirePlusieurs(string $spreadsheetId, array $valeurs): void
    {
        foreach ($valeurs as $a1 => $valeur) {
            [$l, $c] = self::position($a1);
            // Comme l'API : les lignes vides intermédiaires existent.
            $this->fichiers[$spreadsheetId] = array_replace(array_fill(0, $l + 1, []), $this->fichiers[$spreadsheetId]);
            $this->fichiers[$spreadsheetId][$l][$c] = $valeur;
        }
    }

    public function structure(string $spreadsheetId): array
    {
        return ['sheetId' => 7, 'titre' => 'PLANNING TRIMESTRIEL', 'fusions' => $this->fusions[$spreadsheetId] ?? []];
    }

    public function creer(string $titre): array
    {
        if (null !== $this->panne) {
            throw new \RuntimeException($this->panne);
        }
        $id = sprintf('sheet-genere-%016d', ++$this->suivant);
        $this->fichiers[$id] = [];
        $this->noms[$id] = $titre;

        return ['id' => $id, 'sheetId' => 0];
    }

    public function copierFeuille(string $depuis, int $sheetId, string $vers): int
    {
        $this->fichiers[$vers] = $this->lire($depuis);

        return 99;
    }

    /** N'applique que ce que fait le générateur : vider, ajouter ou retirer des colonnes. */
    public function modifier(string $spreadsheetId, array $requetes): void
    {
        foreach ($requetes as $r) {
            $this->requetes[] = $r;
            $grille = &$this->fichiers[$spreadsheetId];
            if (isset($r['updateCells'])) {
                $z = $r['updateCells']['range'];
                for ($l = $z['startRowIndex']; $l < $z['endRowIndex']; ++$l) {
                    for ($c = $z['startColumnIndex']; $c < $z['endColumnIndex']; ++$c) {
                        if (isset($grille[$l][$c])) {
                            $grille[$l][$c] = '';
                        }
                    }
                }
            } elseif (isset($r['insertDimension'])) {
                $z = $r['insertDimension']['range'];
                foreach ($grille as $l => $ligne) {
                    $ligne = array_replace(array_fill(0, max(array_keys($ligne ?: [0 => null])) + 1, null), $ligne);
                    array_splice($ligne, $z['startIndex'], 0, array_fill(0, $z['endIndex'] - $z['startIndex'], null));
                    $grille[$l] = $ligne;
                }
            } elseif (isset($r['deleteDimension'])) {
                $z = $r['deleteDimension']['range'];
                foreach ($grille as $l => $ligne) {
                    $ligne = array_replace(array_fill(0, max(array_keys($ligne ?: [0 => null])) + 1, null), $ligne);
                    array_splice($ligne, $z['startIndex'], $z['endIndex'] - $z['startIndex']);
                    $grille[$l] = $ligne;
                }
            }
            unset($grille);
        }
    }

    /** @return array{int, int} ligne et colonne à partir de 0 */
    private static function position(string $a1): array
    {
        preg_match('/^([A-Z]+)(\d+)$/', $a1, $m);
        $colonne = 0;
        foreach (str_split($m[1]) as $lettre) {
            $colonne = $colonne * 26 + \ord($lettre) - 64;
        }

        return [(int) $m[2] - 1, $colonne - 1];
    }

    /** Ce que ferait un responsable : taper dans une cellule. */
    public function taper(string $spreadsheetId, string $a1, string $valeur): void
    {
        $this->ecrire($spreadsheetId, $a1, $valeur);
        array_pop($this->ecritures);
    }

    /** Numéro de série d'une date, comme dans l'API. */
    public static function serie(string $date): int
    {
        return (int) (new \DateTimeImmutable('1899-12-30'))->diff(new \DateTimeImmutable($date))->days;
    }

    /**
     * Un planning trimestriel minimal : trois samedis de janvier 2027.
     * Colonnes C, D, E ; sono en ligne 9, diaporama en ligne 8.
     *
     * @return list<list<mixed>>
     */
    public static function planning(): array
    {
        $s = [self::serie('2027-01-02'), self::serie('2027-01-09'), self::serie('2027-01-16')];

        return [
            [null, 'ÉGLISE DE TEST'],
            [null, 'PLANNING JANVIER FÉVRIER MARS 2027'],
            [],
            [null, null, ...$s],
            ['RESP', 'ENTRETIEN', "ALINE\nBRUNO\nCÉCILE", 'DORIAN', ''],
            [],
            [],
            ['RESP', "DIAPORAMAS\nPROD. VIDÉO", "FÉLIX\nGASPARD", 'HUGO', "GASPARD \nFELIX"],
            ['RESP', 'SONORISATION', "IRIS\nJULES", 'JULES / KARL', "IRIS\nHUGO"],
            ['RESP', "PRÉSIDENCE\nCATÉCHÈSE", 'LÉA', "RETRAITE\nSPIRITUELLE", 'LÉA'],
            ['CP', "PRÉDICATION\nNANTES", 'PASTEUR', 'LOUIS ARTHUR', 'COMMUNION'],
            [null, "SABBAT\nAPRÈS-MIDI", 'REPAS'],
            [null, 'SONORISATION', 'NE PAS LIRE'],
            [null, 'EN SEMAINE', $s[0] + 1, $s[1] + 1, $s[2] + 1],
            [null, null, 'BAPTÊME'],
            [null, 'MERCREDI 19H30', $s[0] + 4, $s[1] + 4, $s[2] + 4],
            [null, 'NOTE', null, self::serie('2027-01-14'), 'Fête'],
        ];
    }
}
