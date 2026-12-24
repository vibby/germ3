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

    /**
     * Écrit plusieurs cellules de la première feuille, telles quelles.
     *
     * @param array<string, string|int> $valeurs adresse A1 => valeur
     */
    public function ecrirePlusieurs(string $spreadsheetId, array $valeurs): void;

    /**
     * Première feuille : identifiant, nom et cellules fusionnées.
     *
     * @return array{sheetId: int, titre: string, fusions: list<array{startRowIndex: int, endRowIndex: int, startColumnIndex: int, endColumnIndex: int}>}
     */
    public function structure(string $spreadsheetId): array;

    /**
     * Crée un nouveau fichier dans le Drive du compte connecté.
     *
     * @return array{id: string, sheetId: int} le fichier et sa feuille vide
     */
    public function creer(string $titre): array;

    /** Copie une feuille dans un autre fichier ; renvoie l'identifiant de la copie. */
    public function copierFeuille(string $depuis, int $sheetId, string $vers): int;

    /**
     * Modifications de mise en page (spreadsheets.batchUpdate).
     *
     * @param list<array<string, mixed>> $requetes
     */
    public function modifier(string $spreadsheetId, array $requetes): void;
}
