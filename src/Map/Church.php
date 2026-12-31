<?php

namespace App\Map;

use App\Privacy\ContactDetails;
use App\Settings\Settings;

/**
 * La position de l'église sur la carte : l'adresse postale saisie dans les
 * Paramètres (Politique de confidentialité), géocodée par l'IGN. Le résultat
 * est gardé avec l'adresse : il n'est recherché qu'au premier affichage, et
 * de nouveau quand l'adresse change. Un service qui ne répond pas sera
 * réessayé au prochain affichage.
 */
final class Church
{
    private const SETTING = 'eglise_position';

    public function __construct(
        private readonly ContactDetails $contactDetails,
        private readonly Geocoder $geocoder,
        private readonly Settings $settings,
    ) {
    }

    /** @return array{adresse: string, lat: float, lon: float}|null */
    public function position(): ?array
    {
        $adresse = trim($this->contactDetails->address());
        if ('' === $adresse) {
            return null;
        }
        $garde = json_decode($this->settings->read(self::SETTING) ?? '', true);
        if (\is_array($garde) && ($garde['adresse'] ?? null) === $adresse) {
            return null === ($garde['lat'] ?? null) ? null : $garde;
        }
        try {
            $trouve = $this->geocoder->find($adresse);
            // L'adresse peut commencer par le nom de l'association : on réessaie avec les seules lignes chiffrées (rue, code postal).
            if (null === $trouve) {
                $lignes = array_filter(preg_split('/\R|,/u', $adresse) ?: [], fn ($l) => preg_match('/\d/', $l));
                $trouve = [] === $lignes ? null : $this->geocoder->find(implode(' ', $lignes));
            }
        } catch (\RuntimeException) {
            return null;
        }
        $position = ['adresse' => $adresse, 'lat' => $trouve['latitude'] ?? null, 'lon' => $trouve['longitude'] ?? null];
        $this->settings->write(self::SETTING, (string) json_encode($position));

        return null === $position['lat'] ? null : $position;
    }
}
