<?php

namespace App\Planning\Grille;

use App\Entity\Role;

/**
 * Ce qu'on lit d'un Sheet trimestriel, pour les rôles administrés dans l'application.
 */
final class GrilleLue
{
    /**
     * @param array<string, int>                        $colonnes   date (Y-m-d) => indice de colonne (0 = A)
     * @param array<string, int>                        $lignes     clé de rôle => indice de ligne (0 = 1)
     * @param array<string, array<string, string>>      $cellules   clé de rôle => date => texte brut
     * @param array<string, list<string>>               $programmes date => programmes (sainte_cene, retraite)
     */
    public function __construct(
        public readonly array $colonnes,
        public readonly array $lignes,
        public readonly array $cellules,
        public readonly array $programmes,
    ) {
    }

    /** @return list<string> */
    public function samedis(): array
    {
        return array_keys($this->colonnes);
    }

    public function texte(Role $role, string $date): string
    {
        return $this->cellules[$role->getCle()][$date] ?? '';
    }

    /** Adresse A1 de la cellule d'un rôle pour un samedi. */
    public function a1(Role $role, string $date): ?string
    {
        if (!isset($this->lignes[$role->getCle()], $this->colonnes[$date])) {
            return null;
        }

        return self::lettres($this->colonnes[$date]).($this->lignes[$role->getCle()] + 1);
    }

    public static function lettres(int $colonne): string
    {
        $lettres = '';
        for ($n = $colonne + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $lettres = \chr(65 + ($n - 1) % 26).$lettres;
        }

        return $lettres;
    }
}
