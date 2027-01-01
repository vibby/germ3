<?php

namespace App\Planning\Sync;

use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Repository\AssignmentRepository;
use Doctrine\ORM\EntityManagerInterface;

/** The people placed in the Sheet on a position they do not hold. */
final class MissingDuties
{
    public function __construct(
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return list<array{personne: \App\Entity\Person, poste: \App\Entity\Duty, dates: list<string>}> */
    public function of(\App\Entity\Quarter $quarter): array
    {
        $missing = [];
        foreach ($this->slots($quarter) as $a) {
            $key = $a->getPerson()->getId().'-'.$a->getDuty()->getId();
            $missing[$key] ??= ['person' => $a->getPerson(), 'duty' => $a->getDuty(), 'dates' => []];
            $missing[$key]['dates'][] = Synchronizer::readableDate($a->getDate()->format('Y-m-d'));
        }

        return array_values($missing);
    }

    public function addDuty(\App\Entity\Person $person, \App\Entity\Duty $duty): void
    {
        $person->addDuty($duty);
        $this->em->flush();
    }

    /** The person stays in these slots without receiving the position; a new slot will be reported. */
    public function accept(\App\Entity\Person $person, \App\Entity\Duty $duty, \App\Entity\Quarter $quarter): void
    {
        foreach ($this->slots($quarter) as $a) {
            if ($a->getPerson() === $person && $a->getDuty() === $duty) {
                $a->acceptWithoutDuty();
            }
        }
        $this->em->flush();
    }

    /** @return list<\App\Entity\Assignment> */
    private function slots(\App\Entity\Quarter $quarter): array
    {
        return array_values(array_filter(
            $this->assignments->findBy(['quarter' => $quarter, 'acceptedWithoutDuty' => false], ['date' => 'ASC']),
            fn (\App\Entity\Assignment $a) => null !== $a->getPerson() && !$a->getPerson()->canTakeDuty($a->getDuty()),
        ));
    }
}
