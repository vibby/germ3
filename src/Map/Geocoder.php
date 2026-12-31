<?php

namespace App\Map;

/** Trouve les coordonnées GPS d'une adresse postale. */
interface Geocoder
{
    /**
     * @return array{latitude: float, longitude: float, libelle: string}|null null si l'adresse n'est pas trouvée
     *
     * @throws \RuntimeException le service ne répond pas
     */
    public function find(string $adresse): ?array;
}
