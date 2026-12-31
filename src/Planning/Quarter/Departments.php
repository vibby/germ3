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
        $choisis = json_decode($this->settings->read(self::SETTING) ?? '[]', true) ?: [];
        $departements = [];
        foreach (BlankTemplate::rows() as $cle => $ligne) {
            $departements[$cle] = $choisis[$cle] ?? $ligne['departement'];
        }

        return $departements;
    }

    /** @param array<string, mixed> $saisie clé de ligne => département ; une ligne absente garde le sien */
    public function save(array $saisie): void
    {
        $departements = $this->byRow();
        foreach ($departements as $cle => $actuel) {
            if (\is_string($saisie[$cle] ?? null)) {
                $departements[$cle] = mb_substr(Text::name($saisie[$cle]), 0, self::MAX_LENGTH);
            }
        }
        $this->settings->write(self::SETTING, json_encode($departements, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }
}
