<?php

namespace App\Planning\Quarter;

use App\Planning\Grid\Text;
use App\Settings\Settings;

/**
 * Le département de chaque ligne du planning, choisi dans les paramètres et
 * écrit en colonne A à la création d'un Sheet vierge.
 */
final class Departments
{
    public const MAX_LENGTH = 60;
    private const SETTING = 'departements_du_sheet';

    public function __construct(private readonly Settings $settings)
    {
    }

    /** @return array<string, string> clé de ligne => département ('' : aucun) */
    public function byRow(): array
    {
        $chosen = json_decode($this->settings->read(self::SETTING) ?? '[]', true) ?: [];
        $departments = [];
        foreach (BlankTemplate::rows() as $key => $row) {
            $departments[$key] = $chosen[$key] ?? $row['departement'];
        }

        return $departments;
    }

    /** @param array<string, mixed> $input clé de ligne => département ; une ligne absente garde le sien */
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
