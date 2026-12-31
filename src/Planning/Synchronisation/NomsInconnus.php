<?php

namespace App\Planning\Synchronisation;

use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Langue\Impossible;
use App\Planning\Grille\Texte;
use App\Repository\AssignmentRepository;
use App\Repository\PersonRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Les noms lus dans le Sheet qui ne correspondent à personne de connu, et leur résolution. */
final class NomsInconnus
{
    public function __construct(
        private readonly \App\Repository\AssignmentRepository $affectations,
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly EntityManagerInterface $em,
        private readonly NotesConnues $notes,
    ) {
    }

    /** @return list<array{nom: string, places: list<string>, postes: list<string>, proche: ?\App\Entity\Person}> */
    public function du(\App\Entity\Quarter $trimestre): array
    {
        $inconnus = [];
        foreach ($this->affectations->findBy(['quarter' => $trimestre, 'person' => null, 'note' => false], ['date' => 'ASC']) as $a) {
            $cle = Texte::cle($a->getNameInSheet());
            $inconnus[$cle] ??= ['nom' => $a->getNameInSheet(), 'places' => [], 'postes' => [], 'proche' => $this->personnes->laPlusProche($cle)];
            if (!\in_array($a->getDuty()->getLabel(), $inconnus[$cle]['postes'], true)) {
                $inconnus[$cle]['postes'][] = $a->getDuty()->getLabel();
            }
            $inconnus[$cle]['places'][] = sprintf('%s, %s', Synchroniseur::dateLisible($a->getDate()->format('Y-m-d')), mb_strtolower($a->getDuty()->getLabel()));
        }

        return array_values($inconnus);
    }

    /**
     * Crée la personne. Elle reçoit les postes qu'elle tient déjà dans le
     * planning, ou garde ces places sans les postes.
     */
    public function creer(string $nom, bool $avecPostes = true): \App\Entity\Person
    {
        $places = $this->places($nom);
        foreach ($this->personnes->findAll() as $personne) {
            if ($personne->answersTo($nom)) {
                throw Impossible::traduisible('“%nom%” already means %autre%.', ['%nom%' => $nom, '%autre%' => $personne->getName()]);
            }
        }
        $personne = new \App\Entity\Person($nom);
        $this->em->persist($personne);
        $this->placer($personne, $places, $avecPostes);

        return $personne;
    }

    /**
     * Le nom devient une autre orthographe de la personne. Elle reçoit les postes
     * tenus sous ce nom, ou garde ces places sans les postes.
     */
    public function associer(string $nom, \App\Entity\Person $personne, bool $avecPostes): void
    {
        $places = $this->places($nom);
        foreach ($this->personnes->findAll() as $autre) {
            if ($autre !== $personne && $autre->answersTo($nom)) {
                throw Impossible::traduisible('“%nom%” already means %autre%.', ['%nom%' => $nom, '%autre%' => $autre->getName()]);
            }
        }
        if (!$personne->answersTo($nom)) {
            $personne->addAlias($nom);
        }
        $this->placer($personne, $places, $avecPostes);
    }

    /**
     * Ce texte du Sheet n'est pas une personne (« Baptême », une assemblée…) :
     * ses places l'affichent tel quel, et il restera un texte aux prochains imports.
     *
     * @return int le nombre de places concernées
     */
    public function garderCommeTexte(string $nom): int
    {
        $places = $this->places($nom);
        foreach ($places as $affectation) {
            $affectation->setNote($affectation->getNameInSheet(), $affectation->getModifiedBy());
        }
        $this->notes->ajouter($nom);
        $this->em->flush();

        return \count($places);
    }

    /** @return non-empty-list<\App\Entity\Assignment> dans tous les trimestres */
    private function places(string $nom): array
    {
        $cle = Texte::cle($nom);
        $places = array_values(array_filter(
            $this->affectations->findBy(['person' => null, 'note' => false]),
            fn (\App\Entity\Assignment $a) => Texte::cle($a->getNameInSheet()) === $cle,
        ));

        return $places ?: throw Impossible::traduisible('“%nom%” is no longer an unknown name in the schedule.', ['%nom%' => $nom]);
    }

    /** @param list<\App\Entity\Assignment> $places */
    private function placer(\App\Entity\Person $personne, array $places, bool $avecPostes = true): void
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
