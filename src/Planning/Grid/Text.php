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

    public static function withoutAccents(string $text): string
    {
        $translit = \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC');

        return $translit ? $translit->transliterate($text) : $text;
    }

    /** Libellé de ligne : majuscules sans accents, points et espaces réduits. */
    public static function label(string $text): string
    {
        $text = mb_strtoupper(self::withoutAccents($text));
        $text = str_replace('.', ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Un libellé de ligne déjà normalisé correspond-il au motif écrit par un
     * responsable ? « * » à la fin du motif accepte n'importe quelle suite.
     */
    public static function matches(string $reason, string $normalizedLabel): bool
    {
        $expected = self::label(rtrim($reason, '* '));

        return str_ends_with(trim($reason), '*')
            ? str_starts_with($normalizedLabel, $expected)
            : $normalizedLabel === $expected;
    }

    /** Nom de personne : majuscules, espaces réduits ; les accents sont gardés. */
    public static function name(string $text): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /**
     * Clé de comparaison des noms : sans accents ni casse. Un complément entre
     * parenthèses ne compte pas : « Noah (Plessé) » est Noah.
     */
    public static function key(string $name): string
    {
        $without = trim((string) preg_replace('/\([^)]*\)/u', ' ', $name));

        return mb_strtoupper(self::withoutAccents(self::name('' === $without ? $name : $without)));
    }

    /** Texte d'une note sur une seule ligne, comme il s'affiche au planning. */
    public static function note(string $text): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, 255);
    }

    /**
     * Ce morceau de case ressemble-t-il à une note plutôt qu'à un nom : une
     * erreur, un horaire, une question, un mot de programme (« Baptême »,
     * « Explorateurs »…) ou un petit mot de liaison (« Semaine de prière ») ?
     */
    public static function looksLikeNote(string $text): bool
    {
        if (!self::isPerson($text) || preg_match('/[?!:;«»"]|^\(/u', trim($text))) {
            return true;
        }
        // « À » garde son accent : un « A » seul est l'initiale d'un nom (« Pascal A »).
        $text = mb_strtoupper((string) preg_replace('/\([^)]*\)/u', ' ', $text));
        if (preg_match("/(^|\s)[DL]['’]/u", $text)) {
            return true;
        }
        $words = preg_split('/[\s.-]+/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $withoutAccents = array_map([self::class, 'withoutAccents'], $words);

        return [] !== array_intersect($words, self::LINK_WORDS)
            || [] !== array_intersect($withoutAccents, self::PROGRAM_WORDS);
    }

    /** « Pascal P. » et « Pascal G. » : l'initiale est là pour distinguer deux personnes. */
    public static function differentInitials(string $a, string $b): bool
    {
        $initial = static fn (string $name) => preg_match('/ (\p{L})\.?$/u', self::key($name), $m) ? $m[1] : null;

        return null !== $initial($a) && null !== $initial($b) && $initial($a) !== $initial($b);
    }

    /**
     * Ni « Pasteur », ni une erreur de formule du Sheet (« #VALUE! », « #REF! »…),
     * ni un horaire ou une date (« 15H », « MARDI 2/03 ») : un nom n'a pas de chiffre.
     */
    public static function isPerson(string $name): bool
    {
        $name = trim($name);

        return !str_starts_with($name, '#')
            && !preg_match('/\d/u', $name)
            && !\in_array(self::label($name), self::NOT_PEOPLE, true);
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
    public static function split(string $cell, int $slots): array
    {
        $parts = array_values(array_filter(
            self::lines($cell),
            static fn (string $m) => '' !== $m,
        ));
        if (\count($parts) >= $slots) {
            return $parts;
        }

        $result = [];
        foreach ($parts as $part) {
            $words = preg_split('/\s+/u', $part) ?: [];
            if (\count($words) <= 1) {
                $result[] = $part;
                continue;
            }
            $names = [];
            foreach ($words as $word) {
                if ([] !== $names && preg_match('/^\p{Lu}\.?$/u', $word)) {
                    $names[\count($names) - 1] .= ' '.$word;
                } else {
                    $names[] = $word;
                }
            }
            array_push($result, ...$names);
        }

        return $result;
    }

    /**
     * Les noms d'une cellule, place par place. Une ligne vide ou « - » avant un
     * nom laisse la place libre : dans une case partagée par deux postes,
     * « -⏎NOAH » place Noah dans le deuxième.
     *
     * @return list<?string>
     */
    public static function bySlot(string $cell, int $slots): array
    {
        $rows = self::lines(rtrim($cell));
        if (1 === \count($rows) || [] === array_intersect($rows, ['', '-'])) {
            return '-' === trim($cell) ? [] : self::split($cell, $slots);
        }

        return array_map(static fn (string $l) => \in_array($l, ['', '-'], true) ? null : $l, $rows);
    }

    /**
     * Les lignes d'une case. Une ligne tout entière entre parenthèses complète
     * la précédente : « Noah⏎(Plessé) » est une seule personne.
     *
     * @return list<string>
     */
    private static function lines(string $cell): array
    {
        $rows = [];
        foreach (array_map('trim', preg_split('#[\n/]#u', $cell) ?: []) as $row) {
            if ([] !== $rows && '' !== end($rows) && preg_match('/^\(.*\)$/u', $row)) {
                $rows[\count($rows) - 1] .= ' '.$row;
            } else {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** Écrit une liste de noms dans le format du Sheet : un nom par ligne, « - » pour une place libre. */
    public static function join(array $names): string
    {
        return implode("\n", array_map(static fn (?string $n) => $n ?? '-', $names));
    }
}
