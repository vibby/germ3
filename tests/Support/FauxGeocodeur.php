<?php

namespace App\Tests\Support;

use App\Map\Geocoder;

/** Ne joint aucun service : répond depuis une table, et note les adresses demandées. */
final class FauxGeocodeur implements Geocoder
{
    /** @var array<string, array{float, float}> adresse (sur une ligne) => coordonnées */
    public array $knownOnes = [
        '2 place royale 44000 nantes' => [47.214, -1.559],
        '1 rue du jardin 44000 nantes' => [47.2196, -1.5426],
    ];

    /** @var list<string> */
    public array $requests = [];

    public bool $broken = false;

    public function find(string $address): ?array
    {
        $this->requests[] = $address;
        if ($this->broken) {
            throw new \RuntimeException('Le service de géocodage ne répond pas : essai.');
        }
        $key = mb_strtolower(trim((string) preg_replace('/[\s,]+/u', ' ', $address)));
        if (!isset($this->knownOnes[$key])) {
            return null;
        }

        return ['latitude' => $this->knownOnes[$key][0], 'longitude' => $this->knownOnes[$key][1], 'libelle' => ucwords($key)];
    }
}
