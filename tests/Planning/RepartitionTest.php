<?php

namespace App\Tests\Planning;

use App\Planning\Remplissage\Repartition;
use PHPUnit\Framework\TestCase;

final class RepartitionTest extends TestCase
{
    public function testGardeLaSeulePersonnePossiblePourSaPlace(): void
    {
        // La colonne 0 coûte moins pour la ligne 0, mais elle seule peut tenir la ligne 1.
        self::assertSame([1, 0], Repartition::auMoindreCout([[1.0, 50.0], [1.0, null]]));
    }

    public function testLaisseVideQuandPersonneNeConvient(): void
    {
        self::assertSame([null, 0], Repartition::auMoindreCout([[null, null], [3.0, null]]));
        self::assertSame([null], Repartition::auMoindreCout([[]]));
        self::assertSame([], Repartition::auMoindreCout([]));
    }

    public function testTrouveLeMoindreCoutTotal(): void
    {
        mt_srand(7);
        for ($essai = 0; $essai < 50; ++$essai) {
            $couts = [];
            for ($i = 0; $i < 3; ++$i) {
                for ($j = 0; $j < 4; ++$j) {
                    $couts[$i][$j] = (float) mt_rand(0, 100);
                }
            }
            $meilleur = \INF;
            for ($a = 0; $a < 4; ++$a) {
                for ($b = 0; $b < 4; ++$b) {
                    for ($c = 0; $c < 4; ++$c) {
                        if ($a !== $b && $b !== $c && $a !== $c) {
                            $meilleur = min($meilleur, $couts[0][$a] + $couts[1][$b] + $couts[2][$c]);
                        }
                    }
                }
            }
            $choix = Repartition::auMoindreCout($couts);
            self::assertCount(3, array_unique($choix));
            self::assertSame($meilleur, $couts[0][$choix[0]] + $couts[1][$choix[1]] + $couts[2][$choix[2]]);
        }
    }
}
