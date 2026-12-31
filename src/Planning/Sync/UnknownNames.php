<?php

namespace App\Planning\Sync;

use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Language\Impossible;
use App\Planning\Grid\Text;
use App\Repository\AssignmentRepository;
use App\Repository\PersonRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Les noms lus dans le Sheet qui ne correspondent à personne de connu, et leur résolution. */
final class UnknownNames
{
    public function __construct(
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly \App\Repository\PersonRepository $people,
        private readonly EntityManagerInterface $em,
        private readonly KnownNotes $notes,
    ) {
    }

    /** @return list<array{nom: string, places: list<string>, postes: list<string>, proche: ?\App\Entity\Person}> */
    public function of(\App\Entity\Quarter $trimestre): array
    {
        $inconnus = [];
        foreach ($this->assignments->findBy(['quarter' => $trimestre, 'person' => null, 'note' => false], ['date' => 'ASC']) as $a) {
            $cle = Text::key($a->getNameInSheet());
            $inconnus[$cle] ??= ['nom' => $a->getNameInSheet(), 'places' => [], 'postes' => [], 'proche' => $this->people->laPlusProche($cle)];
            if (!\in_array($a->getDuty()->getLabel(), $inconnus[$cle]['postes'], true)) {
                $inconnus[$cle]['postes'][] = $a->getDuty()->getLabel();
            }
            $inconnus[$cle]['places'][] = sprintf('%s, %s', Synchronizer::readableDate($a->getDate()->format('Y-m-d')), mb_strtolower($a->getDuty()->getLabel()));
        }

        return array_values($inconnus);
    }

    /**
     * Crée la personne. Elle reçoit les postes qu'elle tient déjà dans le
     * planning, ou garde ces places sans les postes.
     */
    public function create(string $nom, bool $avecPostes = true): \App\Entity\Person
    {
        $places = $this->slots($nom);
        foreach ($this->people->findAll() as $personne) {
            if ($personne->answersTo($nom)) {
                throw Impossible::translatable('“%nom%” already means %autre%.', ['%nom%' => $nom, '%autre%' => $personne->getName()]);
            }
        }
        $personne = new \App\Entity\Person($nom);
        $this->em->persist($personne);
        $this->assign($personne, $places, $avecPostes);

        return $personne;
    }

    /**
     * Le nom devient une autre orthographe de la personne. Elle reçoit les postes
     * tenus sous ce nom, ou garde ces places sans les postes.
     */
    public function associate(string $nom, \App\Entity\Person $personne, bool $avecPostes): void
    {
        $places = $this->slots($nom);
        foreach ($this->people->findAll() as $autre) {
            if ($autre !== $personne && $autre->answersTo($nom)) {
                throw Impossible::translatable('“%nom%” already means %autre%.', ['%nom%' => $nom, '%autre%' => $autre->getName()]);
            }
        }
        if (!$personne->answersTo($nom)) {
            $personne->addAlias($nom);
        }
        $this->assign($personne, $places, $avecPostes);
    }

    /**
     * Ce texte du Sheet n'est pas une personne (« Baptême », une assemblée…) :
     * ses places l'affichent tel quel, et il restera un texte aux prochains imports.
     *
     * @return int le nombre de places concernées
     */
    public function keepAsText(string $nom): int
    {
        $places = $this->slots($nom);
        foreach ($places as $affectation) {
            $affectation->setNote($affectation->getNameInSheet(), $affectation->getModifiedBy());
        }
        $this->notes->add($nom);
        $this->em->flush();

        return \count($places);
    }

    /** @return non-empty-list<\App\Entity\Assignment> dans tous les trimestres */
    private function slots(string $nom): array
    {
        $cle = Text::key($nom);
        $places = array_values(array_filter(
            $this->assignments->findBy(['person' => null, 'note' => false]),
            fn (\App\Entity\Assignment $a) => Text::key($a->getNameInSheet()) === $cle,
        ));

        return $places ?: throw Impossible::translatable('“%nom%” is no longer an unknown name in the schedule.', ['%nom%' => $nom]);
    }

    /** @param list<\App\Entity\Assignment> $places */
    private function assign(\App\Entity\Person $personne, array $places, bool $avecPostes = true): void
    {
        foreach ($places as $affectation) {
            $affectation->recognize($personne);
            if ($avecPostes) {
                $personne->addDuty($affectation->getDuty());
            } elseif (!$personne->canTakeDuty($affectation->getDuty())) {
                $affectation->acceptWithoutDuty();
            }
        }
        $this->em->flush();
    }
}
