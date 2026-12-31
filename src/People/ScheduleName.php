<?php

namespace App\People;

use App\Entity\Person;
use App\Planning\Grid\Text;
use App\Repository\PersonRepository;

/**
 * Le nom d'une personne dans le planning (et dans le Google Sheet), tiré de
 * son prénom et de son nom de famille : le prénom seul (« LÉA ») ; s'il est
 * déjà pris, avec l'initiale du nom (« LÉA D. », qu'une cellule du Sheet ne
 * coupe pas) ; sinon le nom entier. Une personne garde son nom actuel tant
 * qu'il est l'un de ceux-là : le Sheet continue de l'écrire pareil.
 */
final class ScheduleName
{
    public function __construct(private readonly \App\Repository\PersonRepository $people)
    {
    }

    /** @return string le nom à donner ; s'il est refusé, PersonRepository::refusDuNom dira pourquoi */
    public function for(string $prenom, string $nomDeFamille, ?\App\Entity\Person $personne = null): string
    {
        $prenom = Text::name($prenom);
        $famille = Text::name($nomDeFamille);
        $candidats = array_values(array_unique(array_filter([
            $prenom,
            '' === $famille ? '' : $prenom.' '.mb_substr($famille, 0, 1).'.',
            trim($prenom.' '.$famille),
        ])));
        if (null !== $personne && \in_array($personne->getName(), $candidats, true) && null === $this->people->refusDuNom($personne->getName(), $personne)) {
            return $personne->getName();
        }
        foreach ($candidats as $candidat) {
            if (null === $this->people->refusDuNom($candidat, $personne)) {
                return $candidat;
            }
        }

        return end($candidats) ?: $prenom;
    }
}
