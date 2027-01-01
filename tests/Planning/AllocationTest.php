<?php

namespace App\Tests\Planning;

use App\Planning\Filling\Allocation;
use App\Tests\Support\Given;
use PHPUnit\Framework\TestCase;

final class AllocationTest extends TestCase
{
    public function testKeepsTheOnlyPossiblePersonForTheirSlot(): void
    {
        // Column 0 costs less for row 0, but it alone can hold row 1.
        self::assertSame([1, 0], Allocation::cheapest([[1.0, 50.0], [1.0, null]]));
    }

    public function testLeavesEmptyWhenNobodyFits(): void
    {
        self::assertSame([null, 0], Allocation::cheapest([[null, null], [3.0, null]]));
        self::assertSame([null], Allocation::cheapest([[]]));
        self::assertSame([], Allocation::cheapest([]));
    }

    public function testFindsTheLowestTotalCost(): void
    {
        mt_srand(7);
        for ($attempt = 0; $attempt < 50; ++$attempt) {
            $costs = [];
            for ($i = 0; $i < 3; ++$i) {
                for ($j = 0; $j < 4; ++$j) {
                    $costs[$i][$j] = (float) mt_rand(0, 100);
                }
            }
            $best = \INF;
            for ($a = 0; $a < 4; ++$a) {
                for ($b = 0; $b < 4; ++$b) {
                    for ($c = 0; $c < 4; ++$c) {
                        if ($a !== $b && $b !== $c && $a !== $c) {
                            $best = min($best, $costs[0][$a] + $costs[1][$b] + $costs[2][$c]);
                        }
                    }
                }
            }
            $choices = array_map(Given::found(...), Allocation::cheapest(array_values(array_map(array_values(...), $costs))));
            self::assertCount(3, array_unique($choices));
            self::assertSame($best, $costs[0][$choices[0]] + $costs[1][$choices[1]] + $costs[2][$choices[2]]);
        }
    }
}
