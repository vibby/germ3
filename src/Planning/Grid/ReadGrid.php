<?php

namespace App\Planning\Grid;

use App\Entity\Duty;

/**
 * What is read from a quarterly Sheet, for the positions managed in the application.
 */
final class ReadGrid
{
    /**
     * @param array<string, int>                   $columns  date (Y-m-d) => column index (0 = A)
     * @param array<string, int>                   $rows     position key => row index (0 = 1)
     * @param array<string, array<string, string>> $cells    position key => date => raw text
     * @param array<string, list<string>>          $programs date => programmes (sainte_cene, retraite)
     */
    public function __construct(
        public readonly array $columns,
        public readonly array $rows,
        public readonly array $cells,
        public readonly array $programs,
    ) {
    }

    /** @return list<string> */
    public function saturdays(): array
    {
        return array_keys($this->columns);
    }

    public function text(\App\Entity\Duty $duty, string $date): string
    {
        return $this->cells[$duty->getKey()][$date] ?? '';
    }

    /** A1 address of a position's cell for a Saturday. */
    public function a1(\App\Entity\Duty $duty, string $date): ?string
    {
        if (!isset($this->rows[$duty->getKey()], $this->columns[$date])) {
            return null;
        }

        return self::letters($this->columns[$date]).($this->rows[$duty->getKey()] + 1);
    }

    public static function letters(int $column): string
    {
        $letters = '';
        for ($n = $column + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = \chr(65 + ($n - 1) % 26).$letters;
        }

        return $letters;
    }
}
