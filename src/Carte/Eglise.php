<?php

namespace App\Carte;

use App\Confidentialite\Coordonnees;
use App\Reglages\Reglages;

/**
 * La position de l'église sur la carte : l'adresse postale saisie dans les
 * Paramètres (Politique de confidentialité), géocodée par l'IGN. Le résultat
 * est gardé avec l'adresse : il n'est recherché qu'au premier affichage, et
 * de nouveau quand l'adresse change. Un service qui ne répond pas sera
 * réessayé au prochain affichage.
 */
final class Eglise
{
    private const REGLAGE = 'eglise_position';

    public function __construct(
        private readonly Coordonnees $coordonnees,
        private readonly Geocodeur $geocodeur,
        private readonly Reglages $reglages,
    ) {
    }

    /** @return array{adresse: string, lat: float, lon: float}|null */
    public function position(): ?array
    {
        $adresse = trim($this->coordonnees->adresse());
        if ('' === $adresse) {
            return null;
        }
        $garde = json_decode($this->reglages->lire(self::REGLAGE) ?? '', true);
        if (\is_array($garde) && ($garde['adresse'] ?? null) === $adresse) {
            return null === ($garde['lat'] ?? null) ? null : $garde;
        }
        try {
            $trouve = $this->geocodeur->trouver($adresse);
            // L'adresse peut commencer par le nom de l'association : on réessaie avec les seules lignes chiffrées (rue, code postal).
            if (null === $trouve) {
                $lignes = array_filter(preg_split('/\R|,/u', $adresse) ?: [], fn ($l) => preg_match('/\d/', $l));
                $trouve = [] === $lignes ? null : $this->geocodeur->trouver(implode(' ', $lignes));
            }
        } catch (\RuntimeException) {
            return null;
        }
        $position = ['adresse' => $adresse, 'lat' => $trouve['latitude'] ?? null, 'lon' => $trouve['longitude'] ?? null];
        $this->reglages->ecrire(self::REGLAGE, (string) json_encode($position));

        return null === $position['lat'] ? null : $position;
    }
}
