<?php

namespace App\Planning\Quarter;

use App\Planning\Grid\ReadGrid;
use App\Planning\Grid\GridReader;
use App\Planning\Grid\Text;

/**
 * Content and layout of a blank Sheet, in the image of the existing quarterly
 * schedules: same rows, colours, sizes and merges.
 *
 * The repository is public: no coordinator's name, no contact details, no
 * meeting id here. Column A comes from the settings (see Departments), the
 * rest is to fill in the Sheet.
 */
final class BlankTemplate
{
    /** Index of the first Saturday column (C). */
    private const FIRST = 2;
    private const DATES_ROW = 3;
    private const WEEK_ROW = 22;
    private const WEDNESDAY_ROW = 24;
    private const FOOTER_ROW = 27;
    private const WEEK = 'EN SEMAINE';
    private const WEDNESDAY = "MERCREDI\n19H30";

    /** One colour per month of the quarter, on the Saturdays' row. */
    private const MONTH_COLORS = ['F9CB9C', '00FFFF', 'FFD966'];
    private const GREY = 'CCCCCC';

    /**
     * Rows 5 to 21: default department, label, colour, label size, cell size,
     * height in pixels (null: automatic).
     */
    private const ROWS = [
        ['', 'ENTRETIEN', 'FFFFFF', 10, 11, 73],
        ['', 'SERVICE', 'D9EAD3', 10, 11, 82],
        ['', 'TRÉSORERIE', 'FFFFFF', 10, 11, 33],
        ['', "DIAPORAMAS\nPROD. VIDÉO", 'FFFFBA', 10, 11, 64],
        ['', 'SONORISATION', 'FFFFFF', 10, 11, 64],
        ['', "PRÉSIDENCE\nCATÉCHÈSE", 'FCE5CD', 10, 11, 33],
        ['', 'EXHORTATION', 'FFFFFF', 10, 11, 33],
        ['', 'MUSIQUE', 'FFFFBA', 11, 11, 33],
        ['', 'CHANTRES', 'FFFFFF', 10, 11, 73],
        ['', "MESSAGE\nAUX ENFANTS", 'FFFFBA', 10, 11, 33],
        ['CORPS PASTORAL', "PRÉSIDENCE\nCULTE", 'CCFFFF', 10, 11, 33],
        ['LITURGIE', "LECTURE\nBIBLIQUE", 'FFFFFF', 10, 11, 33],
        ['CORPS PASTORAL', "PRÉDICATION\nNANTES", 'CCFFFF', 10, 11, 44],
        ['', "PRÉDICATION\nNORD LOIRE", 'D9D2E9', 9, 9, 33],
        ['', "PRÉDICATION\nLES BROUZILS", 'C9DAF8', 9, 9, 33],
        ['', "MUSIQUE\nLES BROUZILS", 'C9DAF8', 9, 9, 33],
        ['', "SABBAT\nAPRÈS-MIDI", 'FFF2CC', 10, 11, null],
    ];

    /**
     * The rows that have a department, from top to bottom.
     *
     * @return array<string, array{label: string, department: string, a1: string}> by normalised label
     */
    public static function rows(): array
    {
        $rows = [];
        foreach (self::ROWS as $i => [$department, $label]) {
            $rows[] = [$label, $department, self::DATES_ROW + 2 + $i];
        }
        $rows[] = [self::WEEK, '', self::WEEK_ROW + 1];
        $rows[] = [self::WEDNESDAY, '', self::WEDNESDAY_ROW + 1];

        $byKey = [];
        foreach ($rows as [$label, $department, $row]) {
            $byKey[Text::label($label)] = ['label' => str_replace("\n", ' ', $label), 'department' => $department, 'a1' => 'A'.$row];
        }

        return $byKey;
    }

    /**
     * @param array<string, string> $departments row key => column A
     *
     * @return array<string, string|int> A1 address => value
     */
    public static function cells(QuarterPeriod $period, array $departments): array
    {
        $cells = ['B2' => $period->sheetTitle()];
        foreach ($period->saturdays() as $i => $saturday) {
            $column = ReadGrid::letters(self::FIRST + $i);
            $serial = GridReader::serialFromDate($saturday);
            $cells[$column.(self::DATES_ROW + 1)] = $serial;
            $cells[$column.(self::WEEK_ROW + 1)] = $serial + 1;
            $cells[$column.(self::WEDNESDAY_ROW + 1)] = $serial + 4;
        }
        foreach (self::ROWS as $i => [, $label]) {
            $cells['B'.(self::DATES_ROW + 2 + $i)] = $label;
        }
        foreach (self::rows() as $key => $row) {
            if ('' !== ($departments[$key] ?? '')) {
                $cells[$row['a1']] = $departments[$key];
            }
        }
        $cells['B'.(self::WEEK_ROW + 1)] = self::WEEK;
        $cells['B'.(self::WEDNESDAY_ROW + 1)] = self::WEDNESDAY;
        $cells['G'.(self::FOOTER_ROW + 1)] = 'Version';
        $cells['K'.(self::FOOTER_ROW + 1)] = '* LES PARTICIPANTS AU CULTE DOIVENT SE RÉUNIR POUR PRIER PENDANT LES ANNONCES';

        return $cells;
    }

    /** @return list<array<string, mixed>> spreadsheets.batchUpdate requests */
    public static function layout(int $sheet, QuarterPeriod $period): array
    {
        $saturdays = $period->saturdays();
        $end = self::FIRST + \count($saturdays);
        $zone = fn (int $l0, int $l1, int $c0, int $c1) => [
            'sheetId' => $sheet, 'startRowIndex' => $l0, 'endRowIndex' => $l1, 'startColumnIndex' => $c0, 'endColumnIndex' => $c1,
        ];
        $format = fn (array $zone, array $format) => ['repeatCell' => [
            'range' => $zone, 'cell' => ['userEnteredFormat' => $format], 'fields' => 'userEnteredFormat('.implode(',', array_keys($format)).')',
        ]];
        $merge = fn (array $zone) => ['mergeCells' => ['range' => $zone, 'mergeType' => 'MERGE_ALL']];
        $size = fn (string $dimension, int $start, int $end, int $pixels) => ['updateDimensionProperties' => [
            'range' => ['sheetId' => $sheet, 'dimension' => $dimension, 'startIndex' => $start, 'endIndex' => $end],
            'properties' => ['pixelSize' => $pixels],
            'fields' => 'pixelSize',
        ]];
        $dash = ['style' => 'SOLID'];
        $frame = ['top' => $dash, 'bottom' => $dash, 'left' => $dash, 'right' => $dash];
        $gridLines = $frame + ['innerHorizontal' => $dash, 'innerVertical' => $dash];

        $requests = [
            ['updateSheetProperties' => [
                'properties' => ['sheetId' => $sheet, 'title' => 'PLANNING TRIMESTRIEL', 'gridProperties' => ['frozenRowCount' => self::DATES_ROW + 1, 'hideGridlines' => true]],
                'fields' => 'title,gridProperties.frozenRowCount,gridProperties.hideGridlines',
            ]],
            $format($zone(0, self::FOOTER_ROW + 4, 0, $end), [
                'textFormat' => self::text(11), 'horizontalAlignment' => 'CENTER', 'verticalAlignment' => 'MIDDLE', 'wrapStrategy' => 'WRAP',
            ]),
            $size('COLUMNS', 0, 1, 84),
            $size('COLUMNS', 1, 2, 133),
            $size('COLUMNS', self::FIRST, $end, 130),
            // Titres.
            $merge($zone(0, 1, 1, $end)),
            $merge($zone(1, 2, 1, $end)),
            $format($zone(0, 2, 0, $end), ['textFormat' => self::text(14)]),
            $size('ROWS', 2, 3, 13),
            // Samedis.
            $size('ROWS', self::DATES_ROW, self::DATES_ROW + 1, 35),
            $format($zone(self::DATES_ROW, self::DATES_ROW + 1, self::FIRST, $end), [
                'textFormat' => self::text(14, true), 'numberFormat' => ['type' => 'DATE', 'pattern' => 'd"-"mmm yyyy'],
            ]),
            ['updateBorders' => ['range' => $zone(self::DATES_ROW, self::DATES_ROW + 1, self::FIRST, $end)] + $gridLines],
        ];
        foreach ($saturdays as $i => $saturday) {
            $month = ((int) substr($saturday, 5, 2) - 1) % 3;
            $c = self::FIRST + $i;
            $requests[] = $format($zone(self::DATES_ROW, self::DATES_ROW + 1, $c, $c + 1), ['backgroundColor' => self::color(self::MONTH_COLORS[$month])]);
        }

        // The service and the Sabbath afternoon.
        $start = self::DATES_ROW + 1;
        $after = $start + \count(self::ROWS);
        foreach (self::ROWS as $i => [, , $color, $labelSize, $cellSize, $height]) {
            $l = $start + $i;
            $requests[] = $format($zone($l, $l + 1, 1, 2), ['backgroundColor' => self::color($color), 'textFormat' => self::text($labelSize)]);
            $requests[] = $format($zone($l, $l + 1, self::FIRST, $end), ['backgroundColor' => self::color($color), 'textFormat' => self::text($cellSize)]);
            if (null !== $height) {
                $requests[] = $size('ROWS', $l, $l + 1, $height);
            }
        }
        $requests[] = $format($zone($start, $after, 0, 1), ['backgroundColor' => self::color(self::GREY), 'textFormat' => self::text(9)]);
        $requests[] = ['updateBorders' => ['range' => $zone($start, $after, 1, $end)] + $gridLines];

        // The week: a row of dates and a row to fill, with no line between the two.
        $requests[] = $size('ROWS', self::WEEK_ROW - 1, self::WEEK_ROW, 20);
        foreach ([
            [self::WEEK_ROW, 23, '"DIMANCHE" d', 'FFFFFF', 'FFFFFF'],
            [self::WEDNESDAY_ROW, 26, '"MER. "d', 'D9EAD3', 'B6D7A8'],
        ] as [$l, $height, $reason, $color, $alternate]) {
            $requests[] = $size('ROWS', $l, $l + 1, $height);
            $requests[] = $format($zone($l, $l + 2, 0, 1), ['backgroundColor' => self::color(self::GREY), 'textFormat' => self::text(9)]);
            $requests[] = $format($zone($l, $l + 2, 1, $end), ['backgroundColor' => self::color($color)]);
            if ($alternate !== $color) {
                for ($c = self::FIRST + 1; $c < $end; $c += 2) {
                    $requests[] = $format($zone($l, $l + 2, $c, $c + 1), ['backgroundColor' => self::color($alternate)]);
                }
            }
            $requests[] = $format($zone($l, $l + 1, 1, $end), ['textFormat' => self::text(10)]);
            $requests[] = $format($zone($l, $l + 1, self::FIRST, $end), ['numberFormat' => ['type' => 'DATE', 'pattern' => $reason]]);
            $requests[] = $merge($zone($l, $l + 2, 0, 1));
            $requests[] = $merge($zone($l, $l + 2, 1, 2));
            $requests[] = ['updateBorders' => ['range' => $zone($l, $l + 2, 1, $end)] + $frame + ['innerVertical' => $dash]];
        }

        // Footer: version date, instruction, then a box for the contact details.
        $p = self::FOOTER_ROW;
        $requests[] = $format($zone($p, $p + 4, 1, 10), ['textFormat' => self::text(10), 'horizontalAlignment' => 'LEFT', 'wrapStrategy' => 'OVERFLOW_CELL']);
        $requests[] = $format($zone($p, $p + 1, 6, 7), ['horizontalAlignment' => 'RIGHT']);
        $requests[] = ['repeatCell' => [
            'range' => $zone($p, $p + 1, 7, 8),
            'cell' => [
                'userEnteredValue' => ['formulaValue' => '=TODAY()'],
                'userEnteredFormat' => ['horizontalAlignment' => 'LEFT', 'numberFormat' => ['type' => 'DATE', 'pattern' => 'dd/mm/yyyy']],
            ],
            'fields' => 'userEnteredValue,userEnteredFormat(horizontalAlignment,numberFormat)',
        ]];
        $requests[] = $merge($zone($p, $p + 1, 10, $end));
        $requests[] = $format($zone($p, $p + 1, 10, $end), [
            'backgroundColor' => self::color('CCFFFF'), 'textFormat' => self::text(10, font: 'Verdana'), 'horizontalAlignment' => 'RIGHT',
        ]);
        $requests[] = ['updateBorders' => ['range' => $zone($p, $p + 1, 10, $end)] + $frame];
        $requests[] = $merge($zone($p + 2, $p + 3, 11, $end));
        $requests[] = $merge($zone($p + 3, $p + 4, 11, $end));
        $requests[] = $format($zone($p + 2, $p + 4, 11, $end), ['backgroundColor' => self::color('FFFF00'), 'textFormat' => self::text(11, font: 'Verdana')]);
        $requests[] = ['updateBorders' => ['range' => $zone($p + 2, $p + 4, 11, $end)] + $frame];

        return $requests;
    }

    /** @return array<string, mixed> */
    private static function text(int $size, bool $bold = false, string $font = 'Arial'): array
    {
        return ['fontFamily' => $font, 'fontSize' => $size, 'bold' => $bold];
    }

    /** @return array{red: float, green: float, blue: float} */
    private static function color(string $hex): array
    {
        [$red, $green, $blue] = array_map(fn (string $h) => hexdec($h) / 255, str_split($hex, 2));

        return ['red' => $red, 'green' => $green, 'blue' => $blue];
    }
}
