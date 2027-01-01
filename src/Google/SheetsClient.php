<?php

namespace App\Google;

/**
 * Access to a quarter's Google Sheet. The tests replace it with a fake.
 */
interface SheetsClient
{
    /**
     * Raw values of the first sheet: dates as serial numbers, texts as they
     * are.
     *
     * @return list<list<mixed>>
     */
    public function read(string $spreadsheetId): array;

    /** Writes a value in a cell (A1 notation, first sheet). */
    public function write(string $spreadsheetId, string $a1, string $value): void;

    /**
     * Writes several cells of the first sheet, as they are.
     *
     * @param array<string, string|int> $values A1 address => value
     */
    public function writeMany(string $spreadsheetId, array $values): void;

    /**
     * First sheet: id, name and merged cells.
     *
     * @return array{sheetId: int, title: string, merges: list<array{startRowIndex: int, endRowIndex: int, startColumnIndex: int, endColumnIndex: int}>}
     */
    public function structure(string $spreadsheetId): array;

    /**
     * Creates a new file in the connected account's Drive.
     *
     * @return array{id: string, sheetId: int} the file and its empty sheet
     */
    public function create(string $title): array;

    /** Copies a sheet into another file; returns the copy's id. */
    public function copySheet(string $since, int $sheetId, string $to): int;

    /**
     * Modifications de mise en page (spreadsheets.batchUpdate).
     *
     * @param list<array<string, mixed>> $requests
     */
    public function update(string $spreadsheetId, array $requests): void;
}
