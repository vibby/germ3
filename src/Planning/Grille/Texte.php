<?php

namespace App\Planning\Grille;

/**
 * Normalisation et découpage du texte des cellules du planning.
 */
final class Texte
{
    /** Valeurs qui ne désignent pas une personne : thème, poste générique ou programme. */
    private const NON_PERSONNES = ['PASTEUR', 'SANTE', 'COMMUNION'];

    public static function sansAccents(string $texte): string
    {
        $translit = \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC');

        return $translit ? $translit->transliterate($texte) : $texte;
    }

    /** Libellé de ligne : majuscules sans accents, points et espaces réduits. */
    public static function libelle(string $texte): string
    {
        $texte = mb_strtoupper(self::sansAccents($texte));
        $texte = str_replace('.', ' ', $texte);

        return trim((string) preg_replace('/\s+/u', ' ', $texte));
    }

    /**
     * Un libellé de ligne déjà normalisé correspond-il au motif écrit par un
     * responsable ? « * » à la fin du motif accepte n'importe quelle suite.
     */
    public static function correspond(string $motif, string $libelleNormalise): bool
    {
        $attendu = self::libelle(rtrim($motif, '* '));

        return str_ends_with(trim($motif), '*')
            ? str_starts_with($libelleNormalise, $attendu)
            : $libelleNormalise === $attendu;
    }

    /** Nom de personne : majuscules, espaces réduits ; les accents sont gardés. */
    public static function nom(string $texte): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $texte)));
    }

    /** Clé de comparaison des noms : sans accents ni casse. */
    public static function cle(string $nom): string
    {
        return mb_strtoupper(self::sansAccents(self::nom($nom)));
    }

    /** « Pascal P. » et « Pascal G. » : l'initiale est là pour distinguer deux personnes. */
    public static function initialesDifferentes(string $a, string $b): bool
    {
        $initiale = static fn (string $nom) => preg_match('/ (\p{L})\.?$/u', self::cle($nom), $m) ? $m[1] : null;

        return null !== $initiale($a) && null !== $initiale($b) && $initiale($a) !== $initiale($b);
    }

    /**
     * Ni « Pasteur », ni une erreur de formule du Sheet (« #VALUE! », « #REF! »…),
     * ni un horaire ou une date (« 15H », « MARDI 2/03 ») : un nom n'a pas de chiffre.
     */
    public static function estUnePersonne(string $nom): bool
    {
        $nom = trim($nom);

        return !str_starts_with($nom, '#')
            && !preg_match('/\d/u', $nom)
            && !\in_array(self::libelle($nom), self::NON_PERSONNES, true);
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
    public static function decouper(string $cellule, int $places): array
    {
        $morceaux = array_values(array_filter(
            array_map('trim', preg_split('#[\n/]#u', $cellule) ?: []),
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
    public static function parPlace(string $cellule, int $places): array
    {
        $lignes = array_map('trim', preg_split('#[\n/]#u', rtrim($cellule)) ?: []);
        if (1 === \count($lignes) || [] === array_intersect($lignes, ['', '-'])) {
            return '-' === trim($cellule) ? [] : self::decouper($cellule, $places);
        }

        return array_map(static fn (string $l) => \in_array($l, ['', '-'], true) ? null : $l, $lignes);
    }

    /** Écrit une liste de noms dans le format du Sheet : un nom par ligne, « - » pour une place libre. */
    public static function joindre(array $noms): string
    {
        return implode("\n", array_map(static fn (?string $n) => $n ?? '-', $noms));
    }
}
