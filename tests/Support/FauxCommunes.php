<?php

namespace App\Tests\Support;

use App\Map\Towns;
use App\Map\IgnTowns;

/** Ne joint aucun service : quelques communes inventées pour les essais. */
final class FauxCommunes implements Towns
{
    /** @var array<string, list<string>> commune => codes postaux */
    public array $towns = [
        'Nantes' => ['44000', '44100', '44200', '44300'],
        'Saint-Herblain' => ['44800'],
        'Carquefou' => ['44470'],
        'Thouaré-sur-Loire' => ['44470'],
    ];

    /** @var list<string> les communes portées deux fois (homonymes) */
    public array $homonyms = ['Saint-Denis'];

    public bool $broken = false;

    public function byName(string $town): array
    {
        $this->outage();
        if (\in_array(IgnTowns::key($town), array_map([IgnTowns::class, 'key'], $this->homonyms), true)) {
            return [['commune' => $town, 'codes_postaux' => ['93200']], ['commune' => $town, 'codes_postaux' => ['97400']]];
        }
        foreach ($this->towns as $name => $codes) {
            if (IgnTowns::key($name) === IgnTowns::key($town)) {
                return [['commune' => $name, 'codes_postaux' => $codes]];
            }
        }

        return [];
    }

    public function byPostcode(string $postcode): array
    {
        $this->outage();

        return array_keys(array_filter($this->towns, fn ($codes) => \in_array($postcode, $codes, true)));
    }

    private function outage(): void
    {
        if ($this->broken) {
            throw new \RuntimeException('Le service de géocodage ne répond pas : essai.');
        }
    }
}
