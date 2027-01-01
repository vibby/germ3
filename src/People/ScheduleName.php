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
    public function for(string $firstName, string $lastName, ?\App\Entity\Person $person = null): string
    {
        $firstName = Text::name($firstName);
        $family = Text::name($lastName);
        $candidates = array_values(array_unique(array_filter([
            $firstName,
            '' === $family ? '' : $firstName.' '.mb_substr($family, 0, 1).'.',
            trim($firstName.' '.$family),
        ])));
        if (null !== $person && \in_array($person->getName(), $candidates, true) && null === $this->people->nameRefusalFor($person->getName(), $person)) {
            return $person->getName();
        }
        foreach ($candidates as $candidate) {
            if (null === $this->people->nameRefusalFor($candidate, $person)) {
                return $candidate;
            }
        }

        return end($candidates) ?: $firstName;
    }
}
