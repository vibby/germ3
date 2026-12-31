<?php

namespace App\Planning\Grid;

/**
 * Normalisation et découpage du texte des cellules du planning.
 */
final class Text
{
    /** Valeurs qui ne désignent pas une personne : thème, poste générique ou programme. */
    private const NOT_PEOPLE = ['PASTEUR', 'SANTE', 'COMMUNION'];

    /**
     * Mots d'un programme, d'un groupe ou d'un événement (sans accents) : une
     * case qui en contient un est une note, pas une personne.
     */
    private const PROGRAM_WORDS = [
        'AGAPE', 'AINES', 'AMBASSADEURS', 'ANNULE', 'ANNULEE', 'ASSEMBLEE', 'AVENTURIERS', 'BAPTEME', 'BAPTEMES',
        'BOURGEONS', 'CAMP', 'CENE', 'CHORALE', 'COMMUNION', 'COMPAGNONS', 'CONCERT', 'CONFERENCE', 'CONGRES',
        'CULTE', 'DEDICACE', 'DORCAS', 'ENFANTS', 'EVANGELISATION', 'EXPLORATEURS', 'FAMILLE', 'FAMILLES',
        'FEDERATION', 'FETE', 'JEUNES', 'JEUNESSE', 'MARIAGE', 'MISSION', 'NOEL', 'OBSEQUES', 'PAQUES', 'PASTEUR',
        'PRIERE', 'PROGRAMME', 'REGIONAL', 'REGIONALE', 'REPAS', 'RETRAITE', 'SABBAT', 'SANTE', 'SEMAINE',
        'TEMOIGNAGE', 'TEMOIGNAGES', 'TISONS', 'UNION', 'VISITE',
    ];

    /** Petits mots qui ne sont pas dans un nom tel qu'on l'écrit au planning. */
    private const LINK_WORDS = ['À', 'AU', 'AUX', 'AVEC', 'CHEZ', 'DE', 'DES', 'DU', 'EN', 'ET', 'LA', 'LE', 'LES', 'PAR', 'POUR', 'SUR'];

    public static function withoutAccents(string $texte): string
    {
        $translit = \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC');

        return $translit ? $translit->transliterate($texte) : $texte;
    }

    /** Libellé de ligne : majuscules sans accents, points et espaces réduits. */
    public static function label(string $texte): string
    {
        $texte = mb_strtoupper(self::withoutAccents($texte));
        $texte = str_replace('.', ' ', $texte);

        return trim((string) preg_replace('/\s+/u', ' ', $texte));
    }

    /**
     * Un libellé de ligne déjà normalisé correspond-il au motif écrit par un
     * responsable ? « * » à la fin du motif accepte n'importe quelle suite.
     */
    public static function matches(string $motif, string $libelleNormalise): bool
    {
        $attendu = self::label(rtrim($motif, '* '));

        return str_ends_with(trim($motif), '*')
            ? str_starts_with($libelleNormalise, $attendu)
            : $libelleNormalise === $attendu;
    }

    /** Nom de personne : majuscules, espaces réduits ; les accents sont gardés. */
    public static function name(string $texte): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $texte)));
    }

    /**
     * Clé de comparaison des noms : sans accents ni casse. Un complément entre
     * parenthèses ne compte pas : « Noah (Plessé) » est Noah.
     */
    public static function key(string $nom): string
    {
        $sans = trim((string) preg_replace('/\([^)]*\)/u', ' ', $nom));

        return mb_strtoupper(self::withoutAccents(self::name('' === $sans ? $nom : $sans)));
    }

    /** Texte d'une note sur une seule ligne, comme il s'affiche au planning. */
    public static function note(string $texte): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $texte)), 0, 255);
    }

    /**
     * Ce morceau de case ressemble-t-il à une note plutôt qu'à un nom : une
     * erreur, un horaire, une question, un mot de programme (« Baptême »,
     * « Explorateurs »…) ou un petit mot de liaison (« Semaine de prière ») ?
     */
    public static function looksLikeNote(string $texte): bool
    {
        if (!self::isPerson($texte) || preg_match('/[?!:;«»"]|^\(/u', trim($texte))) {
            return true;
        }
        // « À » garde son accent : un « A » seul est l'initiale d'un nom (« Pascal A »).
        $texte = mb_strtoupper((string) preg_replace('/\([^)]*\)/u', ' ', $texte));
        if (preg_match("/(^|\s)[DL]['’]/u", $texte)) {
            return true;
        }
        $mots = preg_split('/[\s.-]+/u', $texte, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $sansAccents = array_map([self::class, 'withoutAccents'], $mots);

        return [] !== array_intersect($mots, self::LINK_WORDS)
            || [] !== array_intersect($sansAccents, self::PROGRAM_WORDS);
    }

    /** « Pascal P. » et « Pascal G. » : l'initiale est là pour distinguer deux personnes. */
    public static function differentInitials(string $a, string $b): bool
    {
        $initiale = static fn (string $nom) => preg_match('/ (\p{L})\.?$/u', self::key($nom), $m) ? $m[1] : null;

        return null !== $initiale($a) && null !== $initiale($b) && $initiale($a) !== $initiale($b);
    }

    /**
     * Ni « Pasteur », ni une erreur de formule du Sheet (« #VALUE! », « #REF! »…),
     * ni un horaire ou une date (« 15H », « MARDI 2/03 ») : un nom n'a pas de chiffre.
     */
    public static function isPerson(string $nom): bool
    {
        $nom = trim($nom);

        return !str_starts_with($nom, '#')
            && !preg_match('/\d/u', $nom)
            && !\in_array(self::label($nom), self::NOT_PEOPLE, true);
    }

    /**
     * Sépare les noms d'une cellule.
     *
     * Les retours à la ligne et « / » séparent toujours. Un espace ne sépare que
     * si la cellule contient moins de noms que de places : on évite ainsi de
     * couper un nom composé tenu seul. Une initiale (« P. ») reste attachée au
     * prénom qui la précède.
     *
     * @return list<string>
     */
    public static function split(string $cellule, int $places): array
    {
        $morceaux = array_values(array_filter(
            self::lines($cellule),
            static fn (string $m) => '' !== $m,
        ));
        if (\count($morceaux) >= $places) {
            return $morceaux;
        }

        $resultat = [];
        foreach ($morceaux as $morceau) {
            $mots = preg_split('/\s+/u', $morceau) ?: [];
            if (\count($mots) <= 1) {
                $resultat[] = $morceau;
                continue;
            }
            $noms = [];
            foreach ($mots as $mot) {
                if ([] !== $noms && preg_match('/^\p{Lu}\.?$/u', $mot)) {
                    $noms[\count($noms) - 1] .= ' '.$mot;
                } else {
                    $noms[] = $mot;
                }
            }
            array_push($resultat, ...$noms);
        }

        return $resultat;
    }

    /**
     * Les noms d'une cellule, place par place. Une ligne vide ou « - » avant un
     * nom laisse la place libre : dans une case partagée par deux postes,
     * « -⏎NOAH » place Noah dans le deuxième.
     *
     * @return list<?string>
     */
    public static function bySlot(string $cellule, int $places): array
    {
        $lignes = self::lines(rtrim($cellule));
        if (1 === \count($lignes) || [] === array_intersect($lignes, ['', '-'])) {
            return '-' === trim($cellule) ? [] : self::split($cellule, $places);
        }

        return array_map(static fn (string $l) => \in_array($l, ['', '-'], true) ? null : $l, $lignes);
    }

    /**
     * Les lignes d'une case. Une ligne tout entière entre parenthèses complète
     * la précédente : « Noah⏎(Plessé) » est une seule personne.
     *
     * @return list<string>
     */
    private static function lines(string $cellule): array
    {
        $lignes = [];
        foreach (array_map('trim', preg_split('#[\n/]#u', $cellule) ?: []) as $ligne) {
            if ([] !== $lignes && '' !== end($lignes) && preg_match('/^\(.*\)$/u', $ligne)) {
                $lignes[\count($lignes) - 1] .= ' '.$ligne;
            } else {
                $lignes[] = $ligne;
            }
        }

        return $lignes;
    }

    /** Écrit une liste de noms dans le format du Sheet : un nom par ligne, « - » pour une place libre. */
    public static function join(array $noms): string
    {
        return implode("\n", array_map(static fn (?string $n) => $n ?? '-', $noms));
    }
}
