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

    /** @return array{address: string, lat: float, lon: float}|null */
    public function position(): ?array
    {
        $address = trim($this->contactDetails->address());
        if ('' === $address) {
            return null;
        }
        $kept = json_decode($this->settings->read(self::SETTING) ?? '', true);
        if (\is_array($kept) && ($kept['address'] ?? null) === $address) {
            return null === ($kept['lat'] ?? null) ? null : $kept;
        }
        try {
            $found = $this->geocoder->find($address);
            // L'adresse peut commencer par le nom de l'association : on réessaie avec les seules lignes chiffrées (rue, code postal).
            if (null === $found) {
                $rows = array_filter(preg_split('/\R|,/u', $address) ?: [], fn ($l) => preg_match('/\d/', $l));
                $found = [] === $rows ? null : $this->geocoder->find(implode(' ', $rows));
            }
        } catch (\RuntimeException) {
            return null;
        }
        $position = ['address' => $address, 'lat' => $found['latitude'] ?? null, 'lon' => $found['longitude'] ?? null];
        $this->settings->write(self::SETTING, (string) json_encode($position));

        return null === $position['lat'] ? null : $position;
    }
}
