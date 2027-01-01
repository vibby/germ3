<?php

namespace App\Planning\Quarter;

use App\Planning\Grid\Text;
use App\Settings\Settings;
use App\Support\Values;

/**
 * The department of each row of the schedule, chosen in the settings and
 * written in column A when a blank Sheet is created.
 */
final class Departments
{
    public const MAX_LENGTH = 60;
    private const SETTING = 'departements_du_sheet';

    public function __construct(private readonly Settings $settings)
    {
    }

    /** @return array<string, string> row key => department ('': none) */
    public function byRow(): array
    {
        $chosen = Values::decode($this->settings->read(self::SETTING) ?? '[]');
        $departments = [];
        foreach (BlankTemplate::rows() as $key => $row) {
            $departments[$key] = Values::nullableString($chosen, $key) ?? $row['department'];
        }

        return $departments;
    }

    /** @param array<string, mixed> $input row key => department; a missing row keeps its own */
    public function save(array $input): void
    {
        $departments = $this->byRow();
        foreach ($departments as $key => $current) {
            if (\is_string($input[$key] ?? null)) {
                $departments[$key] = mb_substr(Text::name($input[$key]), 0, self::MAX_LENGTH);
            }
        }
        $this->settings->write(self::SETTING, json_encode($departments, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }
}
