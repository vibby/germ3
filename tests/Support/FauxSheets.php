<?php

namespace App\Tests\Support;

use App\Google\SheetsClient;
use App\Planning\Grille\GrilleLue;

/** Un Google Sheet en mémoire, avec des prénoms inventés. */
final class FauxSheets implements SheetsClient
{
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
        ];
    }
}
