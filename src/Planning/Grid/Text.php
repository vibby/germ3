<?php

namespace App\Planning\Grid;

/**
 * Normalising and splitting the text of the schedule's cells.
 */
final class Text
{
    /** Values that do not stand for a person: theme, generic position or programme. */
    private const NOT_PEOPLE = ['PASTEUR', 'SANTE', 'COMMUNION'];

    /**
     * Words of a programme, a group or an event (without accents): a cell
     * that holds one is a note, not a person.
     */
    private const PROGRAM_WORDS = [
        'AGAPE', 'AINES', 'AMBASSADEURS', 'ANNULE', 'ANNULEE', 'ASSEMBLEE', 'AVENTURIERS', 'BAPTEME', 'BAPTEMES',
        'BOURGEONS', 'CAMP', 'CENE', 'CHORALE', 'COMMUNION', 'COMPAGNONS', 'CONCERT', 'CONFERENCE', 'CONGRES',
        'CULTE', 'DEDICACE', 'DORCAS', 'ENFANTS', 'EVANGELISATION', 'EXPLORATEURS', 'FAMILLE', 'FAMILLES',
        'FEDERATION', 'FETE', 'JEUNES', 'JEUNESSE', 'MARIAGE', 'MISSION', 'NOEL', 'OBSEQUES', 'PAQUES', 'PASTEUR',
        'PRIERE', 'PROGRAMME', 'REGIONAL', 'REGIONALE', 'REPAS', 'RETRAITE', 'SABBAT', 'SANTE', 'SEMAINE',
        'TEMOIGNAGE', 'TEMOIGNAGES', 'TISONS', 'UNION', 'VISITE',
    ];

    /** Small words that are not in a name as it is written in the schedule. */
    private const LINK_WORDS = ['À', 'AU', 'AUX', 'AVEC', 'CHEZ', 'DE', 'DES', 'DU', 'EN', 'ET', 'LA', 'LE', 'LES', 'PAR', 'POUR', 'SUR'];

    public static function withoutAccents(string $text): string
    {
        $translit = \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC');

        return $translit?->transliterate($text) ?: $text;
    }

    /** Row label: capitals without accents, dots and spaces reduced. */
    public static function label(string $text): string
    {
        $text = mb_strtoupper(self::withoutAccents($text));
        $text = str_replace('.', ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Does an already normalised row label match the pattern written by a
     * coordinator? "*" at the end of the pattern accepts any continuation.
     */
    public static function matches(string $reason, string $normalizedLabel): bool
    {
        $expected = self::label(rtrim($reason, '* '));

        return str_ends_with(trim($reason), '*')
            ? str_starts_with($normalizedLabel, $expected)
            : $normalizedLabel === $expected;
    }

    /** A person's name: capitals, spaces reduced; accents are kept. */
    public static function name(string $text): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /**
     * Comparison key for names: without accents or case. An addition in
     * brackets does not count: "Noah (Plessé)" is Noah.
     */
    public static function key(string $name): string
    {
        $without = trim((string) preg_replace('/\([^)]*\)/u', ' ', $name));

        return mb_strtoupper(self::withoutAccents(self::name('' === $without ? $name : $without)));
    }

    /** A note's text on a single line, as shown in the schedule. */
    public static function note(string $text): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, 255);
    }

    /**
     * Does this piece of a cell look like a note rather than a name: an
     * error, a time, a question, a programme word ("Baptême",
     * "Explorateurs"…) or a small linking word ("Semaine de prière")?
     */
    public static function looksLikeNote(string $text): bool
    {
        if (!self::isPerson($text) || preg_match('/[?!:;«»"]|^\(/u', trim($text))) {
            return true;
        }
        // "À" keeps its accent: a lone "A" is a name's initial ("Pascal A").
        $text = mb_strtoupper((string) preg_replace('/\([^)]*\)/u', ' ', $text));
        if (preg_match("/(^|\s)[DL]['’]/u", $text)) {
            return true;
        }
        $words = preg_split('/[\s.-]+/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $withoutAccents = array_map([self::class, 'withoutAccents'], $words);

        return [] !== array_intersect($words, self::LINK_WORDS)
            || [] !== array_intersect($withoutAccents, self::PROGRAM_WORDS);
    }

    /** "Pascal P." and "Pascal G.": the initial is there to tell two people apart. */
    public static function differentInitials(string $a, string $b): bool
    {
        $initial = static fn (string $name) => preg_match('/ (\p{L})\.?$/u', self::key($name), $m) ? $m[1] : null;

        return null !== $initial($a) && null !== $initial($b) && $initial($a) !== $initial($b);
    }

    /**
     * Neither "Pasteur", nor a Sheet formula error ("#VALUE!", "#REF!"…), nor
     * a time or a date ("15H", "MARDI 2/03"): a name has no digit.
     */
    public static function isPerson(string $name): bool
    {
        $name = trim($name);

        return !str_starts_with($name, '#')
            && !preg_match('/\d/u', $name)
            && !\in_array(self::label($name), self::NOT_PEOPLE, true);
    }

    /**
     * Splits the names of a cell.
     *
     * Line breaks and "/" always split. A space only splits if the cell holds
     * fewer names than slots: this avoids cutting a compound name held alone.
     * An initial ("P.") stays attached to the first name before it.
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
     * The names of a cell, slot by slot. An empty line or "-" before a name
     * leaves the slot free: in a cell shared by two positions, "-⏎NOAH" puts
     * Noah in the second one.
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
     * The lines of a cell. A line entirely in brackets completes the previous
     * one: "Noah⏎(Plessé)" is a single person.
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

    /**
     * Writes a list of names in the Sheet's format: one name per line, "-" for a free slot.
     *
     * @param list<?string> $names
     */
    public static function join(array $names): string
    {
        return implode("\n", array_map(static fn (?string $n) => $n ?? '-', $names));
    }
}
