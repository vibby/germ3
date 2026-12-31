<?php

namespace App\Tests\Support;

use App\Map\Towns;
use App\Map\IgnTowns;

/** Ne joint aucun service : quelques communes inventées pour les essais. */
final class FauxCommunes implements Towns
{
    /** @var array<string, list<string>> commune => codes postaux */
    public array $communes = [
        'Nantes' => ['44000', '44100', '44200', '44300'],
        'Saint-Herblain' => ['44800'],
        'Carquefou' => ['44470'],
        'Thouaré-sur-Loire' => ['44470'],
    ];

    /** @var list<string> les communes portées deux fois (homonymes) */
    public array $homonymes = ['Saint-Denis'];

    public bool $enPanne = false;

    public function byName(string $commune): array
    {
        $this->panne();
        if (\in_array(IgnTowns::key($commune), array_map([IgnTowns::class, 'key'], $this->homonymes), true)) {
            return [['commune' => $commune, 'codes_postaux' => ['93200']], ['commune' => $commune, 'codes_postaux' => ['97400']]];
        }
        foreach ($this->communes as $nom => $codes) {
            if (IgnTowns::key($nom) === IgnTowns::key($commune)) {
                return [['commune' => $nom, 'codes_postaux' => $codes]];
            }
        }

        return [];
    }

    public function byPostcode(string $codePostal): array
    {
        $this->panne();

        return array_keys(array_filter($this->communes, fn ($codes) => \in_array($codePostal, $codes, true)));
    }

    private function panne(): void
    {
        if ($this->enPanne) {
            throw new \RuntimeException('Le service de géocodage ne répond pas : essai.');
        }
    }
}
