<?php

namespace App\Planning\Grid;

use App\Entity\Duty;

/**
 * Ce qu'on lit d'un Sheet trimestriel, pour les postes administrés dans l'application.
 */
final class ReadGrid
{
    /**
     * @param array<string, int>                        $columns   date (Y-m-d) => indice de colonne (0 = A)
     * @param array<string, int>                        $rows     clé de poste => indice de ligne (0 = 1)
     * @param array<string, array<string, string>>      $cells   clé de poste => date => texte brut
     * @param array<string, list<string>>               $programs date => programmes (sainte_cene, retraite)
     */
    public function __construct(
        public readonly array $columns,
        public readonly array $rows,
        public readonly array $cells,
        public readonly array $programs,
    ) {
    }

    /** @return list<string> */
    public function saturdays(): array
    {
        return array_keys($this->columns);
    }

    public function text(\App\Entity\Duty $poste, string $date): string
    {
        return $this->cells[$poste->getKey()][$date] ?? '';
    }

    /** Adresse A1 de la cellule d'un poste pour un samedi. */
    public function a1(\App\Entity\Duty $poste, string $date): ?string
    {
        if (!isset($this->rows[$poste->getKey()], $this->columns[$date])) {
            return null;
        }

        return self::letters($this->columns[$date]).($this->rows[$poste->getKey()] + 1);
    }

    public static function letters(int $colonne): string
    {
        $lettres = '';
        for ($n = $colonne + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $lettres = \chr(65 + ($n - 1) % 26).$lettres;
        }

        return $lettres;
    }
}
