<?php

namespace App\Planning\Filling;

/** Répartit au moindre coût (méthode hongroise) : une colonne au plus par ligne, et inversement. */
final class Allocation
{
    /** Une ligne reste vide seulement si aucune colonne permise n'est libre. */
    private const EMPTY = 1e6;
    private const FORBIDDEN = 1e9;

    /**
     * @param list<list<?float>> $costs ligne => colonne => coût ; null : interdit
     *
     * @return list<?int> ligne => colonne choisie, ou null
     */
    public static function cheapest(array $costs): array
    {
        $n = \count($costs);
        if (0 === $n) {
            return [];
        }
        $real = \count($costs[0]);
        // Une colonne « vide » par ligne : il y a toujours une solution.
        $m = $real + $n;
        $cost = fn (int $i, int $j): float => $j > $real ? self::EMPTY : ($costs[$i - 1][$j - 1] ?? self::FORBIDDEN);

        $u = array_fill(0, $n + 1, 0.0);
        $v = array_fill(0, $m + 1, 0.0);
        $rowOf = $path = array_fill(0, $m + 1, 0);
        for ($i = 1; $i <= $n; ++$i) {
            $rowOf[0] = $i;
            $j0 = 0;
            $min = array_fill(0, $m + 1, \INF);
            $seen = array_fill(0, $m + 1, false);
            do {
                $seen[$j0] = true;
                $i0 = $rowOf[$j0];
                $delta = \INF;
                $j1 = 0;
                for ($j = 1; $j <= $m; ++$j) {
                    if ($seen[$j]) {
                        continue;
                    }
                    $reduced = $cost($i0, $j) - $u[$i0] - $v[$j];
                    if ($reduced < $min[$j]) {
                        $min[$j] = $reduced;
                        $path[$j] = $j0;
                    }
                    if ($min[$j] < $delta) {
                        $delta = $min[$j];
                        $j1 = $j;
                    }
                }
                for ($j = 0; $j <= $m; ++$j) {
                    if ($seen[$j]) {
                        $u[$rowOf[$j]] += $delta;
                        $v[$j] -= $delta;
                    } else {
                        $min[$j] -= $delta;
                    }
                }
                $j0 = $j1;
            } while (0 !== $rowOf[$j0]);
            do {
                $j1 = $path[$j0];
                $rowOf[$j0] = $rowOf[$j1];
                $j0 = $j1;
            } while (0 !== $j0);
        }

        $choices = array_fill(0, $n, null);
        for ($j = 1; $j <= $real; ++$j) {
            if ($rowOf[$j] > 0) {
                $choices[$rowOf[$j] - 1] = $j - 1;
            }
        }

        return $choices;
    }
}
