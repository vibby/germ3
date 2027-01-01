<?php

namespace App\Tests\Support;

use App\Google\SheetsClient;
use App\Planning\Grid\ReadGrid;

/** A Google Sheet in memory, with invented first names. */
final class FakeSheets implements SheetsClient
{
    /** Error message returned by create(), to simulate a Google outage. */
    public ?string $outage = null;

    /** @var array<string, list<list<mixed>>> */
    public array $files = [];

    /** @var list<array{string, string, string}> */
    public array $writes = [];

    public function read(string $spreadsheetId): array
    {
        return $this->files[$spreadsheetId] ?? throw new \RuntimeException('Sheet inconnu');
    }

    public function write(string $spreadsheetId, string $a1, string $value): void
    {
        $this->writes[] = [$spreadsheetId, $a1, $value];
        preg_match('/^([A-Z]+)(\d+)$/', $a1, $m);
        $column = 0;
        foreach (str_split($m[1]) as $letter) {
            $column = $column * 26 + \ord($letter) - 64;
        }
        $this->files[$spreadsheetId][(int) $m[2] - 1][$column - 1] = $value;
    }

    /** @var array<string, list<array<string, int>>> merged cells per file */
    public array $merges = [];

    /** @var array<string, string> nom de fichier par identifiant */
    public array $names = [];

    /** @var list<array<string, mixed>> */
    public array $requests = [];

    private int $following = 0;

    public function writeMany(string $spreadsheetId, array $values): void
    {
        foreach ($values as $a1 => $value) {
            [$l, $c] = self::position($a1);
            // Like the API: the empty rows in between exist.
            $this->files[$spreadsheetId] = array_replace(array_fill(0, $l + 1, []), $this->files[$spreadsheetId]);
            $this->files[$spreadsheetId][$l][$c] = $value;
        }
    }

    public function structure(string $spreadsheetId): array
    {
        return ['sheetId' => 7, 'title' => 'PLANNING TRIMESTRIEL', 'merges' => $this->merges[$spreadsheetId] ?? []];
    }

    public function create(string $title): array
    {
        if (null !== $this->outage) {
            throw new \RuntimeException($this->outage);
        }
        $id = sprintf('sheet-genere-%016d', ++$this->following);
        $this->files[$id] = [];
        $this->names[$id] = $title;

        return ['id' => $id, 'sheetId' => 0];
    }

    public function copySheet(string $since, int $sheetId, string $to): int
    {
        $this->files[$to] = $this->read($since);

        return 99;
    }

    /** Only applies what the generator does: empty, add or remove columns. */
    public function update(string $spreadsheetId, array $requests): void
    {
        foreach ($requests as $r) {
            $this->requests[] = $r;
            $grid = &$this->files[$spreadsheetId];
            if (isset($r['updateCells'])) {
                $z = $r['updateCells']['range'];
                for ($l = $z['startRowIndex']; $l < $z['endRowIndex']; ++$l) {
                    for ($c = $z['startColumnIndex']; $c < $z['endColumnIndex']; ++$c) {
                        if (isset($grid[$l][$c])) {
                            $grid[$l][$c] = '';
                        }
                    }
                }
            } elseif (isset($r['insertDimension'])) {
                $z = $r['insertDimension']['range'];
                foreach ($grid as $l => $row) {
                    $row = array_replace(array_fill(0, max(array_keys($row ?: [0 => null])) + 1, null), $row);
                    array_splice($row, $z['startIndex'], 0, array_fill(0, $z['endIndex'] - $z['startIndex'], null));
                    $grid[$l] = $row;
                }
            } elseif (isset($r['deleteDimension'])) {
                $z = $r['deleteDimension']['range'];
                foreach ($grid as $l => $row) {
                    $row = array_replace(array_fill(0, max(array_keys($row ?: [0 => null])) + 1, null), $row);
                    array_splice($row, $z['startIndex'], $z['endIndex'] - $z['startIndex']);
                    $grid[$l] = $row;
                }
            }
            unset($grid);
        }
    }

    /** @return array{int, int} row and column from 0 */
    private static function position(string $a1): array
    {
        preg_match('/^([A-Z]+)(\d+)$/', $a1, $m);
        $column = 0;
        foreach (str_split($m[1]) as $letter) {
            $column = $column * 26 + \ord($letter) - 64;
        }

        return [(int) $m[2] - 1, $column - 1];
    }

    /** What a coordinator would do: type into a cell. */
    public function type(string $spreadsheetId, string $a1, string $value): void
    {
        $this->write($spreadsheetId, $a1, $value);
        array_pop($this->writes);
    }

    /** Serial number of a date, as in the API. */
    public static function serial(string $date): int
    {
        return (int) (new \DateTimeImmutable('1899-12-30'))->diff(new \DateTimeImmutable($date))->days;
    }

    /**
     * A minimal quarterly schedule: three Saturdays of January 2027.
     * Columns C, D, E; sound on row 9, slides on row 8.
     *
     * @return list<list<mixed>>
     */
    public static function schedule(): array
    {
        $s = [self::serial('2027-01-02'), self::serial('2027-01-09'), self::serial('2027-01-16')];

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
            [null, 'NOTE', null, self::serial('2027-01-14'), 'Fête'],
        ];
    }
}
