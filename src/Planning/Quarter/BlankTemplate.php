<?php

namespace App\Planning\Quarter;

use App\Planning\Grid\ReadGrid;
use App\Planning\Grid\GridReader;
use App\Planning\Grid\Text;

/**
 * Contenu et mise en page d'un Sheet vierge, à l'image des plannings
 * trimestriels existants : mêmes lignes, couleurs, tailles et fusions.
 *
 * Le dépôt est public : ni nom de responsable, ni coordonnées, ni identifiant
 * de réunion ici. La colonne A vient des paramètres (voir Departements), le reste
 * est à remplir dans le Sheet.
 */
final class BlankTemplate
{
    /** Indice de la première colonne de samedi (C). */
    private const FIRST = 2;
    private const DATES_ROW = 3;
    private const WEEK_ROW = 22;
    private const WEDNESDAY_ROW = 24;
    private const FOOTER_ROW = 27;
    private const WEEK = 'EN SEMAINE';
    private const WEDNESDAY = "MERCREDI\n19H30";

    /** Une couleur par mois du trimestre, sur la ligne des samedis. */
    private const MONTH_COLORS = ['F9CB9C', '00FFFF', 'FFD966'];
    private const GREY = 'CCCCCC';

    /**
     * Lignes 5 à 21 : département par défaut, libellé, couleur, taille du libellé, taille
     * des cellules, hauteur en pixels (null : automatique).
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
     * Les lignes qui ont un département, de haut en bas.
     *
     * @return array<string, array{libelle: string, departement: string, a1: string}> par libellé normalisé
     */
    public static function rows(): array
    {
        $lignes = [];
        foreach (self::ROWS as $i => [$departement, $libelle]) {
            $lignes[] = [$libelle, $departement, self::DATES_ROW + 2 + $i];
        }
        $lignes[] = [self::WEEK, '', self::WEEK_ROW + 1];
        $lignes[] = [self::WEDNESDAY, '', self::WEDNESDAY_ROW + 1];

        $parCle = [];
        foreach ($lignes as [$libelle, $departement, $ligne]) {
            $parCle[Text::label($libelle)] = ['libelle' => str_replace("\n", ' ', $libelle), 'departement' => $departement, 'a1' => 'A'.$ligne];
        }

        return $parCle;
    }

    /**
     * @param array<string, string> $departements clé de ligne => colonne A
     *
     * @return array<string, string|int> adresse A1 => valeur
     */
    public static function cells(QuarterPeriod $periode, array $departements): array
    {
        $cellules = ['B2' => $periode->sheetTitle()];
        foreach ($periode->saturdays() as $i => $samedi) {
            $colonne = ReadGrid::letters(self::FIRST + $i);
            $serie = GridReader::serialFromDate($samedi);
            $cellules[$colonne.(self::DATES_ROW + 1)] = $serie;
            $cellules[$colonne.(self::WEEK_ROW + 1)] = $serie + 1;
            $cellules[$colonne.(self::WEDNESDAY_ROW + 1)] = $serie + 4;
        }
        foreach (self::ROWS as $i => [, $libelle]) {
            $cellules['B'.(self::DATES_ROW + 2 + $i)] = $libelle;
        }
        foreach (self::rows() as $cle => $ligne) {
            if ('' !== ($departements[$cle] ?? '')) {
                $cellules[$ligne['a1']] = $departements[$cle];
            }
        }
        $cellules['B'.(self::WEEK_ROW + 1)] = self::WEEK;
        $cellules['B'.(self::WEDNESDAY_ROW + 1)] = self::WEDNESDAY;
        $cellules['G'.(self::FOOTER_ROW + 1)] = 'Version';
        $cellules['K'.(self::FOOTER_ROW + 1)] = '* LES PARTICIPANTS AU CULTE DOIVENT SE RÉUNIR POUR PRIER PENDANT LES ANNONCES';

        return $cellules;
    }

    /** @return list<array<string, mixed>> requêtes de spreadsheets.batchUpdate */
    public static function layout(int $feuille, QuarterPeriod $periode): array
    {
        $samedis = $periode->saturdays();
        $fin = self::FIRST + \count($samedis);
        $zone = fn (int $l0, int $l1, int $c0, int $c1) => [
            'sheetId' => $feuille, 'startRowIndex' => $l0, 'endRowIndex' => $l1, 'startColumnIndex' => $c0, 'endColumnIndex' => $c1,
        ];
        $format = fn (array $zone, array $format) => ['repeatCell' => [
            'range' => $zone, 'cell' => ['userEnteredFormat' => $format], 'fields' => 'userEnteredFormat('.implode(',', array_keys($format)).')',
        ]];
        $fusion = fn (array $zone) => ['mergeCells' => ['range' => $zone, 'mergeType' => 'MERGE_ALL']];
        $taille = fn (string $dimension, int $debut, int $fin, int $pixels) => ['updateDimensionProperties' => [
            'range' => ['sheetId' => $feuille, 'dimension' => $dimension, 'startIndex' => $debut, 'endIndex' => $fin],
            'properties' => ['pixelSize' => $pixels],
            'fields' => 'pixelSize',
        ]];
        $trait = ['style' => 'SOLID'];
        $cadre = ['top' => $trait, 'bottom' => $trait, 'left' => $trait, 'right' => $trait];
        $quadrillage = $cadre + ['innerHorizontal' => $trait, 'innerVertical' => $trait];

        $requetes = [
            ['updateSheetProperties' => [
                'properties' => ['sheetId' => $feuille, 'title' => 'PLANNING TRIMESTRIEL', 'gridProperties' => ['frozenRowCount' => self::DATES_ROW + 1, 'hideGridlines' => true]],
                'fields' => 'title,gridProperties.frozenRowCount,gridProperties.hideGridlines',
            ]],
            $format($zone(0, self::FOOTER_ROW + 4, 0, $fin), [
                'textFormat' => self::text(11), 'horizontalAlignment' => 'CENTER', 'verticalAlignment' => 'MIDDLE', 'wrapStrategy' => 'WRAP',
            ]),
            $taille('COLUMNS', 0, 1, 84),
            $taille('COLUMNS', 1, 2, 133),
            $taille('COLUMNS', self::FIRST, $fin, 130),
            // Titres.
            $fusion($zone(0, 1, 1, $fin)),
            $fusion($zone(1, 2, 1, $fin)),
            $format($zone(0, 2, 0, $fin), ['textFormat' => self::text(14)]),
            $taille('ROWS', 2, 3, 13),
            // Samedis.
            $taille('ROWS', self::DATES_ROW, self::DATES_ROW + 1, 35),
            $format($zone(self::DATES_ROW, self::DATES_ROW + 1, self::FIRST, $fin), [
                'textFormat' => self::text(14, true), 'numberFormat' => ['type' => 'DATE', 'pattern' => 'd"-"mmm yyyy'],
            ]),
            ['updateBorders' => ['range' => $zone(self::DATES_ROW, self::DATES_ROW + 1, self::FIRST, $fin)] + $quadrillage],
        ];
        foreach ($samedis as $i => $samedi) {
            $mois = ((int) substr($samedi, 5, 2) - 1) % 3;
            $c = self::FIRST + $i;
            $requetes[] = $format($zone(self::DATES_ROW, self::DATES_ROW + 1, $c, $c + 1), ['backgroundColor' => self::color(self::MONTH_COLORS[$mois])]);
        }

        // Le culte et le sabbat après-midi.
        $debut = self::DATES_ROW + 1;
        $apres = $debut + \count(self::ROWS);
        foreach (self::ROWS as $i => [, , $couleur, $tailleLibelle, $tailleCellules, $hauteur]) {
            $l = $debut + $i;
            $requetes[] = $format($zone($l, $l + 1, 1, 2), ['backgroundColor' => self::color($couleur), 'textFormat' => self::text($tailleLibelle)]);
            $requetes[] = $format($zone($l, $l + 1, self::FIRST, $fin), ['backgroundColor' => self::color($couleur), 'textFormat' => self::text($tailleCellules)]);
            if (null !== $hauteur) {
                $requetes[] = $taille('ROWS', $l, $l + 1, $hauteur);
            }
        }
        $requetes[] = $format($zone($debut, $apres, 0, 1), ['backgroundColor' => self::color(self::GREY), 'textFormat' => self::text(9)]);
        $requetes[] = ['updateBorders' => ['range' => $zone($debut, $apres, 1, $fin)] + $quadrillage];

        // La semaine : une ligne de dates et une ligne à remplir, sans trait entre les deux.
        $requetes[] = $taille('ROWS', self::WEEK_ROW - 1, self::WEEK_ROW, 20);
        foreach ([
            [self::WEEK_ROW, 23, '"DIMANCHE" d', 'FFFFFF', 'FFFFFF'],
            [self::WEDNESDAY_ROW, 26, '"MER. "d', 'D9EAD3', 'B6D7A8'],
        ] as [$l, $hauteur, $motif, $couleur, $alternee]) {
            $requetes[] = $taille('ROWS', $l, $l + 1, $hauteur);
            $requetes[] = $format($zone($l, $l + 2, 0, 1), ['backgroundColor' => self::color(self::GREY), 'textFormat' => self::text(9)]);
            $requetes[] = $format($zone($l, $l + 2, 1, $fin), ['backgroundColor' => self::color($couleur)]);
            if ($alternee !== $couleur) {
                for ($c = self::FIRST + 1; $c < $fin; $c += 2) {
                    $requetes[] = $format($zone($l, $l + 2, $c, $c + 1), ['backgroundColor' => self::color($alternee)]);
                }
            }
            $requetes[] = $format($zone($l, $l + 1, 1, $fin), ['textFormat' => self::text(10)]);
            $requetes[] = $format($zone($l, $l + 1, self::FIRST, $fin), ['numberFormat' => ['type' => 'DATE', 'pattern' => $motif]]);
            $requetes[] = $fusion($zone($l, $l + 2, 0, 1));
            $requetes[] = $fusion($zone($l, $l + 2, 1, 2));
            $requetes[] = ['updateBorders' => ['range' => $zone($l, $l + 2, 1, $fin)] + $cadre + ['innerVertical' => $trait]];
        }

        // Bas de page : date de version, consigne, puis un cadre pour les coordonnées.
        $p = self::FOOTER_ROW;
        $requetes[] = $format($zone($p, $p + 4, 1, 10), ['textFormat' => self::text(10), 'horizontalAlignment' => 'LEFT', 'wrapStrategy' => 'OVERFLOW_CELL']);
        $requetes[] = $format($zone($p, $p + 1, 6, 7), ['horizontalAlignment' => 'RIGHT']);
        $requetes[] = ['repeatCell' => [
            'range' => $zone($p, $p + 1, 7, 8),
            'cell' => [
                'userEnteredValue' => ['formulaValue' => '=TODAY()'],
                'userEnteredFormat' => ['horizontalAlignment' => 'LEFT', 'numberFormat' => ['type' => 'DATE', 'pattern' => 'dd/mm/yyyy']],
            ],
            'fields' => 'userEnteredValue,userEnteredFormat(horizontalAlignment,numberFormat)',
        ]];
        $requetes[] = $fusion($zone($p, $p + 1, 10, $fin));
        $requetes[] = $format($zone($p, $p + 1, 10, $fin), [
            'backgroundColor' => self::color('CCFFFF'), 'textFormat' => self::text(10, police: 'Verdana'), 'horizontalAlignment' => 'RIGHT',
        ]);
        $requetes[] = ['updateBorders' => ['range' => $zone($p, $p + 1, 10, $fin)] + $cadre];
        $requetes[] = $fusion($zone($p + 2, $p + 3, 11, $fin));
        $requetes[] = $fusion($zone($p + 3, $p + 4, 11, $fin));
        $requetes[] = $format($zone($p + 2, $p + 4, 11, $fin), ['backgroundColor' => self::color('FFFF00'), 'textFormat' => self::text(11, police: 'Verdana')]);
        $requetes[] = ['updateBorders' => ['range' => $zone($p + 2, $p + 4, 11, $fin)] + $cadre];

        return $requetes;
    }

    /** @return array<string, mixed> */
    private static function text(int $taille, bool $gras = false, string $police = 'Arial'): array
    {
        return ['fontFamily' => $police, 'fontSize' => $taille, 'bold' => $gras];
    }

    /** @return array{red: float, green: float, blue: float} */
    private static function color(string $hexa): array
    {
        [$rouge, $vert, $bleu] = array_map(fn (string $h) => hexdec($h) / 255, str_split($hexa, 2));

        return ['red' => $rouge, 'green' => $vert, 'blue' => $bleu];
    }
}
