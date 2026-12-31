<?php

namespace App\Personnes;

use App\Entity\Personne;
use App\Planning\Grille\Texte;
use App\Repository\PersonneRepository;

/**
 * Le nom d'une personne dans le planning (et dans le Google Sheet), tiré de
 * son prénom et de son nom de famille : le prénom seul (« LÉA ») ; s'il est
 * déjà pris, avec l'initiale du nom (« LÉA D. », qu'une cellule du Sheet ne
 * coupe pas) ; sinon le nom entier. Une personne garde son nom actuel tant
 * qu'il est l'un de ceux-là : le Sheet continue de l'écrire pareil.
 */
final class NomDuPlanning
{
    public function __construct(private readonly PersonneRepository $personnes)
    {
    }

    /** @return string le nom à donner ; s'il est refusé, PersonneRepository::refusDuNom dira pourquoi */
    public function pour(string $prenom, string $nomDeFamille, ?Personne $personne = null): string
    {
        $prenom = Texte::nom($prenom);
        $famille = Texte::nom($nomDeFamille);
        $candidats = array_values(array_unique(array_filter([
            $prenom,
            '' === $famille ? '' : $prenom.' '.mb_substr($famille, 0, 1).'.',
            trim($prenom.' '.$famille),
        ])));
        if (null !== $personne && \in_array($personne->getNom(), $candidats, true) && null === $this->personnes->refusDuNom($personne->getNom(), $personne)) {
            return $personne->getNom();
        }
        foreach ($candidats as $candidat) {
            if (null === $this->personnes->refusDuNom($candidat, $personne)) {
                return $candidat;
            }
        }

        return end($candidats) ?: $prenom;
    }
}
