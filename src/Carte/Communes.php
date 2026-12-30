<?php

namespace App\Carte;

/** Relie les communes et les codes postaux, pour compléter une adresse saisie à moitié. */
interface Communes
{
    /**
     * @return list<array{commune: string, codes_postaux: list<string>}> les communes de ce nom (homonymes compris), vide si aucune
     *
     * @throws \RuntimeException le service ne répond pas
     */
    public function parNom(string $commune): array;

    /**
     * @return list<string> les communes que dessert ce code postal, vide si aucune
     *
     * @throws \RuntimeException le service ne répond pas
     */
    public function parCodePostal(string $codePostal): array;
}
