<?php

namespace App\Planning\Trimestre;

use App\Planning\Grille\Texte;
use App\Reglages\Reglages;

/**
 * Le département de chaque ligne du planning, choisi dans les paramètres et
 * écrit en colonne A à la création d'un Sheet vierge.
 */
final class Departements
{
    public const LONGUEUR_MAX = 60;
    private const REGLAGE = 'departements_du_sheet';

    public function __construct(private readonly Reglages $reglages)
    {
    }

    /** @return array<string, string> clé de ligne => département ('' : aucun) */
    public function parLigne(): array
    {
        $choisis = json_decode($this->reglages->lire(self::REGLAGE) ?? '[]', true) ?: [];
        $departements = [];
        foreach (ModeleVierge::lignes() as $cle => $ligne) {
            $departements[$cle] = $choisis[$cle] ?? $ligne['departement'];
        }

        return $departements;
    }

    /** @param array<string, mixed> $saisie clé de ligne => département ; une ligne absente garde le sien */
    public function enregistrer(array $saisie): void
    {
        $departements = $this->parLigne();
        foreach ($departements as $cle => $actuel) {
            if (\is_string($saisie[$cle] ?? null)) {
                $departements[$cle] = mb_substr(Texte::nom($saisie[$cle]), 0, self::LONGUEUR_MAX);
            }
        }
        $this->reglages->ecrire(self::REGLAGE, json_encode($departements, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }
}
