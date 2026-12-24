<?php

namespace App\Planning\Trimestre;

use App\Planning\Grille\GrilleLue;
use App\Planning\Grille\LecteurGrille;
use App\Planning\Grille\Texte;

/**
 * Contenu et mise en page d'un Sheet vierge, à l'image des plannings
 * trimestriels existants : mêmes lignes, couleurs, tailles et fusions.
 *
 * Le dépôt est public : ni nom de responsable, ni coordonnées, ni identifiant
 * de réunion ici. La colonne A vient des paramètres (voir Departements), le reste
 * est à remplir dans le Sheet.
 */
final class ModeleVierge
{
    /** Indice de la première colonne de samedi (C). */
    private const PREMIERE = 2;
    private const LIGNE_DATES = 3;
    private const LIGNE_SEMAINE = 22;
    private const LIGNE_MERCREDI = 24;
    private const LIGNE_PIED = 27;
    private const SEMAINE = 'EN SEMAINE';
    private const MERCREDI = "MERCREDI\n19H30";

    /** Une couleur par mois du trimestre, sur la ligne des samedis. */
    private const COULEURS_MOIS = ['F9CB9C', '00FFFF', 'FFD966'];
    private const GRIS = 'CCCCCC';

    /**
     * Lignes 5 à 21 : département par défaut, libellé, couleur, taille du libellé, taille
     * des cellules, hauteur en pixels (null : automatique).
     */
    private const LIGNES = [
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
    public static function lignes(): array
    {
        $lignes = [];
        foreach (self::LIGNES as $i => [$departement, $libelle]) {
            $lignes[] = [$libelle, $departement, self::LIGNE_DATES + 2 + $i];
        }
        $lignes[] = [self::SEMAINE, '', self::LIGNE_SEMAINE + 1];
        $lignes[] = [self::MERCREDI, '', self::LIGNE_MERCREDI + 1];

        $parCle = [];
        foreach ($lignes as [$libelle, $departement, $ligne]) {
            $parCle[Texte::libelle($libelle)] = ['libelle' => str_replace("\n", ' ', $libelle), 'departement' => $departement, 'a1' => 'A'.$ligne];
        }

        return $parCle;
    }

    /**
     * @param array<string, string> $departements clé de ligne => colonne A
     *
     * @return array<string, string|int> adresse A1 => valeur
     */
    public static function cellules(PeriodeTrimestre $periode, array $departements): array
    {
        $cellules = ['B2' => $periode->titreDansLeSheet()];
        foreach ($periode->samedis() as $i => $samedi) {
            $colonne = GrilleLue::lettres(self::PREMIERE + $i);
            $serie = LecteurGrille::serieDepuisDate($samedi);
            $cellules[$colonne.(self::LIGNE_DATES + 1)] = $serie;
            $cellules[$colonne.(self::LIGNE_SEMAINE + 1)] = $serie + 1;
            $cellules[$colonne.(self::LIGNE_MERCREDI + 1)] = $serie + 4;
        }
        foreach (self::LIGNES as $i => [, $libelle]) {
            $cellules['B'.(self::LIGNE_DATES + 2 + $i)] = $libelle;
        }
        foreach (self::lignes() as $cle => $ligne) {
            if ('' !== ($departements[$cle] ?? '')) {
                $cellules[$ligne['a1']] = $departements[$cle];
            }
        }
        $cellules['B'.(self::LIGNE_SEMAINE + 1)] = self::SEMAINE;
        $cellules['B'.(self::LIGNE_MERCREDI + 1)] = self::MERCREDI;
        $cellules['G'.(self::LIGNE_PIED + 1)] = 'Version';
        $cellules['K'.(self::LIGNE_PIED + 1)] = '* LES PARTICIPANTS AU CULTE DOIVENT SE RÉUNIR POUR PRIER PENDANT LES ANNONCES';

        return $cellules;
    }

    /** @return list<array<string, mixed>> requêtes de spreadsheets.batchUpdate */
    public static function miseEnPage(int $feuille, PeriodeTrimestre $periode): array
    {
        $samedis = $periode->samedis();
        $fin = self::PREMIERE + \count($samedis);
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
                'properties' => ['sheetId' => $feuille, 'title' => 'PLANNING TRIMESTRIEL', 'gridProperties' => ['frozenRowCount' => self::LIGNE_DATES + 1, 'hideGridlines' => true]],
                'fields' => 'title,gridProperties.frozenRowCount,gridProperties.hideGridlines',
            ]],
            $format($zone(0, self::LIGNE_PIED + 4, 0, $fin), [
                'textFormat' => self::texte(11), 'horizontalAlignment' => 'CENTER', 'verticalAlignment' => 'MIDDLE', 'wrapStrategy' => 'WRAP',
            ]),
            $taille('COLUMNS', 0, 1, 84),
            $taille('COLUMNS', 1, 2, 133),
            $taille('COLUMNS', self::PREMIERE, $fin, 130),
            // Titres.
            $fusion($zone(0, 1, 1, $fin)),
            $fusion($zone(1, 2, 1, $fin)),
            $format($zone(0, 2, 0, $fin), ['textFormat' => self::texte(14)]),
            $taille('ROWS', 2, 3, 13),
            // Samedis.
            $taille('ROWS', self::LIGNE_DATES, self::LIGNE_DATES + 1, 35),
            $format($zone(self::LIGNE_DATES, self::LIGNE_DATES + 1, self::PREMIERE, $fin), [
                'textFormat' => self::texte(14, true), 'numberFormat' => ['type' => 'DATE', 'pattern' => 'd"-"mmm yyyy'],
            ]),
            ['updateBorders' => ['range' => $zone(self::LIGNE_DATES, self::LIGNE_DATES + 1, self::PREMIERE, $fin)] + $quadrillage],
        ];
        foreach ($samedis as $i => $samedi) {
            $mois = ((int) substr($samedi, 5, 2) - 1) % 3;
            $c = self::PREMIERE + $i;
            $requetes[] = $format($zone(self::LIGNE_DATES, self::LIGNE_DATES + 1, $c, $c + 1), ['backgroundColor' => self::couleur(self::COULEURS_MOIS[$mois])]);
        }

        // Le culte et le sabbat après-midi.
        $debut = self::LIGNE_DATES + 1;
        $apres = $debut + \count(self::LIGNES);
        foreach (self::LIGNES as $i => [, , $couleur, $tailleLibelle, $tailleCellules, $hauteur]) {
            $l = $debut + $i;
            $requetes[] = $format($zone($l, $l + 1, 1, 2), ['backgroundColor' => self::couleur($couleur), 'textFormat' => self::texte($tailleLibelle)]);
            $requetes[] = $format($zone($l, $l + 1, self::PREMIERE, $fin), ['backgroundColor' => self::couleur($couleur), 'textFormat' => self::texte($tailleCellules)]);
            if (null !== $hauteur) {
                $requetes[] = $taille('ROWS', $l, $l + 1, $hauteur);
            }
        }
        $requetes[] = $format($zone($debut, $apres, 0, 1), ['backgroundColor' => self::couleur(self::GRIS), 'textFormat' => self::texte(9)]);
        $requetes[] = ['updateBorders' => ['range' => $zone($debut, $apres, 1, $fin)] + $quadrillage];

        // La semaine : une ligne de dates et une ligne à remplir, sans trait entre les deux.
        $requetes[] = $taille('ROWS', self::LIGNE_SEMAINE - 1, self::LIGNE_SEMAINE, 20);
        foreach ([
            [self::LIGNE_SEMAINE, 23, '"DIMANCHE" d', 'FFFFFF', 'FFFFFF'],
            [self::LIGNE_MERCREDI, 26, '"MER. "d', 'D9EAD3', 'B6D7A8'],
        ] as [$l, $hauteur, $motif, $couleur, $alternee]) {
            $requetes[] = $taille('ROWS', $l, $l + 1, $hauteur);
            $requetes[] = $format($zone($l, $l + 2, 0, 1), ['backgroundColor' => self::couleur(self::GRIS), 'textFormat' => self::texte(9)]);
            $requetes[] = $format($zone($l, $l + 2, 1, $fin), ['backgroundColor' => self::couleur($couleur)]);
            if ($alternee !== $couleur) {
                for ($c = self::PREMIERE + 1; $c < $fin; $c += 2) {
                    $requetes[] = $format($zone($l, $l + 2, $c, $c + 1), ['backgroundColor' => self::couleur($alternee)]);
                }
            }
            $requetes[] = $format($zone($l, $l + 1, 1, $fin), ['textFormat' => self::texte(10)]);
            $requetes[] = $format($zone($l, $l + 1, self::PREMIERE, $fin), ['numberFormat' => ['type' => 'DATE', 'pattern' => $motif]]);
            $requetes[] = $fusion($zone($l, $l + 2, 0, 1));
            $requetes[] = $fusion($zone($l, $l + 2, 1, 2));
            $requetes[] = ['updateBorders' => ['range' => $zone($l, $l + 2, 1, $fin)] + $cadre + ['innerVertical' => $trait]];
        }

        // Bas de page : date de version, consigne, puis un cadre pour les coordonnées.
        $p = self::LIGNE_PIED;
        $requetes[] = $format($zone($p, $p + 4, 1, 10), ['textFormat' => self::texte(10), 'horizontalAlignment' => 'LEFT', 'wrapStrategy' => 'OVERFLOW_CELL']);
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
            'backgroundColor' => self::couleur('CCFFFF'), 'textFormat' => self::texte(10, police: 'Verdana'), 'horizontalAlignment' => 'RIGHT',
        ]);
        $requetes[] = ['updateBorders' => ['range' => $zone($p, $p + 1, 10, $fin)] + $cadre];
        $requetes[] = $fusion($zone($p + 2, $p + 3, 11, $fin));
        $requetes[] = $fusion($zone($p + 3, $p + 4, 11, $fin));
        $requetes[] = $format($zone($p + 2, $p + 4, 11, $fin), ['backgroundColor' => self::couleur('FFFF00'), 'textFormat' => self::texte(11, police: 'Verdana')]);
        $requetes[] = ['updateBorders' => ['range' => $zone($p + 2, $p + 4, 11, $fin)] + $cadre];

        return $requetes;
    }

    /** @return array<string, mixed> */
    private static function texte(int $taille, bool $gras = false, string $police = 'Arial'): array
    {
        return ['fontFamily' => $police, 'fontSize' => $taille, 'bold' => $gras];
    }

    /** @return array{red: float, green: float, blue: float} */
    private static function couleur(string $hexa): array
    {
        [$rouge, $vert, $bleu] = array_map(fn (string $h) => hexdec($h) / 255, str_split($hexa, 2));

        return ['red' => $rouge, 'green' => $vert, 'blue' => $bleu];
    }
}
