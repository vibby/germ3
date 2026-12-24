<?php

namespace App\Planning\Remplissage;

/** Répartit au moindre coût (méthode hongroise) : une colonne au plus par ligne, et inversement. */
final class Repartition
{
    /** Une ligne reste vide seulement si aucune colonne permise n'est libre. */
    private const VIDE = 1e6;
    private const INTERDIT = 1e9;

    /**
     * @param list<list<?float>> $couts ligne => colonne => coût ; null : interdit
     *
     * @return list<?int> ligne => colonne choisie, ou null
     */
    public static function auMoindreCout(array $couts): array
    {
        $n = \count($couts);
        if (0 === $n) {
            return [];
        }
        $reelles = \count($couts[0]);
        // Une colonne « vide » par ligne : il y a toujours une solution.
        $m = $reelles + $n;
        $cout = fn (int $i, int $j): float => $j > $reelles ? self::VIDE : ($couts[$i - 1][$j - 1] ?? self::INTERDIT);

        $u = array_fill(0, $n + 1, 0.0);
        $v = array_fill(0, $m + 1, 0.0);
        $ligneDe = $chemin = array_fill(0, $m + 1, 0);
        for ($i = 1; $i <= $n; ++$i) {
            $ligneDe[0] = $i;
            $j0 = 0;
            $min = array_fill(0, $m + 1, \INF);
            $vu = array_fill(0, $m + 1, false);
            do {
                $vu[$j0] = true;
                $i0 = $ligneDe[$j0];
                $delta = \INF;
                $j1 = 0;
                for ($j = 1; $j <= $m; ++$j) {
                    if ($vu[$j]) {
                        continue;
                    }
                    $reduit = $cout($i0, $j) - $u[$i0] - $v[$j];
                    if ($reduit < $min[$j]) {
                        $min[$j] = $reduit;
                        $chemin[$j] = $j0;
                    }
                    if ($min[$j] < $delta) {
                        $delta = $min[$j];
                        $j1 = $j;
                    }
                }
                for ($j = 0; $j <= $m; ++$j) {
                    if ($vu[$j]) {
                        $u[$ligneDe[$j]] += $delta;
                        $v[$j] -= $delta;
                    } else {
                        $min[$j] -= $delta;
                    }
                }
                $j0 = $j1;
            } while (0 !== $ligneDe[$j0]);
            do {
                $j1 = $chemin[$j0];
                $ligneDe[$j0] = $ligneDe[$j1];
                $j0 = $j1;
            } while (0 !== $j0);
        }

        $choix = array_fill(0, $n, null);
        for ($j = 1; $j <= $reelles; ++$j) {
            if ($ligneDe[$j] > 0) {
                $choix[$ligneDe[$j] - 1] = $j - 1;
            }
        }

        return $choix;
    }
}
