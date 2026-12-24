<?php

namespace App\Google;

/**
 * Accès au Google Sheet d'un trimestre. Les tests le remplacent par un faux.
 */
interface SheetsClient
{
    /**
     * Valeurs brutes de la première feuille : dates en numéros de série,
     * textes tels quels.
     *
     * @return list<list<mixed>>
     */
    public function lire(string $spreadsheetId): array;

    /** Écrit une valeur dans une cellule (notation A1, première feuille). */
    public function ecrire(string $spreadsheetId, string $a1, string $valeur): void;
}
