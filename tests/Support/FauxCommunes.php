<?php

namespace App\Tests\Support;

use App\Carte\Communes;
use App\Carte\CommunesIgn;

/** Ne joint aucun service : quelques communes inventées pour les essais. */
final class FauxCommunes implements Communes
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

    public function parNom(string $commune): array
    {
        $this->panne();
        if (\in_array(CommunesIgn::cle($commune), array_map([CommunesIgn::class, 'cle'], $this->homonymes), true)) {
            return [['commune' => $commune, 'codes_postaux' => ['93200']], ['commune' => $commune, 'codes_postaux' => ['97400']]];
        }
        foreach ($this->communes as $nom => $codes) {
            if (CommunesIgn::cle($nom) === CommunesIgn::cle($commune)) {
                return [['commune' => $nom, 'codes_postaux' => $codes]];
            }
        }

        return [];
    }

    public function parCodePostal(string $codePostal): array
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
