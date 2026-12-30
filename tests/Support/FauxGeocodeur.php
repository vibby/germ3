<?php

namespace App\Tests\Support;

use App\Carte\Geocodeur;

/** Ne joint aucun service : répond depuis une table, et note les adresses demandées. */
final class FauxGeocodeur implements Geocodeur
{
    /** @var array<string, array{float, float}> adresse (sur une ligne) => coordonnées */
    public array $connues = [
        '2 place royale 44000 nantes' => [47.214, -1.559],
        '1 rue du jardin 44000 nantes' => [47.2196, -1.5426],
    ];

    /** @var list<string> */
    public array $demandes = [];

    public bool $enPanne = false;

    public function trouver(string $adresse): ?array
    {
        $this->demandes[] = $adresse;
        if ($this->enPanne) {
            throw new \RuntimeException('Le service de géocodage ne répond pas : essai.');
        }
        $cle = mb_strtolower(trim((string) preg_replace('/[\s,]+/u', ' ', $adresse)));
        if (!isset($this->connues[$cle])) {
            return null;
        }

        return ['latitude' => $this->connues[$cle][0], 'longitude' => $this->connues[$cle][1], 'libelle' => ucwords($cle)];
    }
}
