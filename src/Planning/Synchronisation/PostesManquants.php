<?php

namespace App\Planning\Synchronisation;

use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Repository\AssignmentRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Les personnes placées dans le Sheet sur un poste qu'elles n'ont pas. */
final class PostesManquants
{
    public function __construct(
        private readonly \App\Repository\AssignmentRepository $affectations,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return list<array{personne: \App\Entity\Person, poste: \App\Entity\Duty, dates: list<string>}> */
    public function du(\App\Entity\Quarter $trimestre): array
    {
        $manquants = [];
        foreach ($this->places($trimestre) as $a) {
            $cle = $a->getPerson()->getId().'-'.$a->getDuty()->getId();
            $manquants[$cle] ??= ['personne' => $a->getPerson(), 'poste' => $a->getDuty(), 'dates' => []];
            $manquants[$cle]['dates'][] = Synchroniseur::dateLisible($a->getDate()->format('Y-m-d'));
        }

        return array_values($manquants);
    }

    public function ajouterLePoste(\App\Entity\Person $personne, \App\Entity\Duty $poste): void
    {
        $personne->addDuty($poste);
        $this->em->flush();
    }

    /** La personne reste à ces places sans recevoir le poste ; une nouvelle place sera signalée. */
    public function accepter(\App\Entity\Person $personne, \App\Entity\Duty $poste, \App\Entity\Quarter $trimestre): void
    {
        foreach ($this->places($trimestre) as $a) {
            if ($a->getPerson() === $personne && $a->getDuty() === $poste) {
                $a->acceptWithoutDuty();
            }
        }
        $this->em->flush();
    }

    /** @return list<\App\Entity\Assignment> */
    private function places(\App\Entity\Quarter $trimestre): array
    {
        return array_values(array_filter(
            $this->affectations->findBy(['quarter' => $trimestre, 'acceptedWithoutDuty' => false], ['date' => 'ASC']),
            fn (\App\Entity\Assignment $a) => null !== $a->getPerson() && !$a->getPerson()->canTakeDuty($a->getDuty()),
        ));
    }
}
