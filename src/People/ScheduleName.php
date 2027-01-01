<?php

namespace App\People;

use App\Entity\Person;
use App\Planning\Grid\Text;
use App\Repository\PersonRepository;

/**
 * A person's name in the schedule (and in the Google Sheet), taken from their
 * first name and surname: the first name alone ("LÉA"); if it is already
 * taken, with the surname's initial ("LÉA D.", which a Sheet cell does not
 * wrap); otherwise the full name. A person keeps their current name as long
 * as it is one of these: the Sheet keeps writing it the same way.
 */
final class ScheduleName
{
    public function __construct(private readonly \App\Repository\PersonRepository $people)
    {
    }

    /** @return string the name to give; if it is refused, PersonRepository::nameRefusalFor says why */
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
