<?php

namespace App\Planning\Sync;

use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Repository\AssignmentRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Les personnes placées dans le Sheet sur un poste qu'elles n'ont pas. */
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
            $missing[$key] ??= ['personne' => $a->getPerson(), 'poste' => $a->getDuty(), 'dates' => []];
            $missing[$key]['dates'][] = Synchronizer::readableDate($a->getDate()->format('Y-m-d'));
        }

        return array_values($missing);
    }

    public function addDuty(\App\Entity\Person $person, \App\Entity\Duty $duty): void
    {
        $person->addDuty($duty);
        $this->em->flush();
    }

    /** La personne reste à ces places sans recevoir le poste ; une nouvelle place sera signalée. */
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
