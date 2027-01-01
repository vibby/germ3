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

/** The names read in the Sheet that match nobody known, and how they are resolved. */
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
    public function of(\App\Entity\Quarter $quarter): array
    {
        $unknown = [];
        foreach ($this->assignments->findBy(['quarter' => $quarter, 'person' => null, 'note' => false], ['date' => 'ASC']) as $a) {
            $key = Text::key($a->getNameInSheet());
            $unknown[$key] ??= ['name' => $a->getNameInSheet(), 'slots' => [], 'duties' => [], 'near' => $this->people->nearest($key)];
            if (!\in_array($a->getDuty()->getLabel(), $unknown[$key]['duties'], true)) {
                $unknown[$key]['duties'][] = $a->getDuty()->getLabel();
            }
            $unknown[$key]['slots'][] = sprintf('%s, %s', Synchronizer::readableDate($a->getDate()->format('Y-m-d')), mb_strtolower($a->getDuty()->getLabel()));
        }

        return array_values($unknown);
    }

    /**
     * Creates the person. They receive the positions they already hold in the
     * schedule, or keep these slots without the positions.
     */
    public function create(string $name, bool $withDuties = true): \App\Entity\Person
    {
        $slots = $this->slots($name);
        foreach ($this->people->findAll() as $person) {
            if ($person->answersTo($name)) {
                throw Impossible::translatable('“%name%” already means %other%.', ['%name%' => $name, '%other%' => $person->getName()]);
            }
        }
        $person = new \App\Entity\Person($name);
        $this->em->persist($person);
        $this->assign($person, $slots, $withDuties);

        return $person;
    }

    /**
     * The name becomes another spelling of the person. They receive the
     * positions held under this name, or keep these slots without the positions.
     */
    public function associate(string $name, \App\Entity\Person $person, bool $withDuties): void
    {
        $slots = $this->slots($name);
        foreach ($this->people->findAll() as $other) {
            if ($other !== $person && $other->answersTo($name)) {
                throw Impossible::translatable('“%name%” already means %other%.', ['%name%' => $name, '%other%' => $other->getName()]);
            }
        }
        if (!$person->answersTo($name)) {
            $person->addAlias($name);
        }
        $this->assign($person, $slots, $withDuties);
    }

    /**
     * This Sheet text is not a person ("Baptême", an assembly…): its slots
     * show it as it is, and it will stay a text on the next imports.
     *
     * @return int the number of slots concerned
     */
    public function keepAsText(string $name): int
    {
        $slots = $this->slots($name);
        foreach ($slots as $assignment) {
            $assignment->setNote($assignment->getNameInSheet(), $assignment->getModifiedBy());
        }
        $this->notes->add($name);
        $this->em->flush();

        return \count($slots);
    }

    /** @return non-empty-list<\App\Entity\Assignment> in every quarter */
    private function slots(string $name): array
    {
        $key = Text::key($name);
        $slots = array_values(array_filter(
            $this->assignments->findBy(['person' => null, 'note' => false]),
            fn (\App\Entity\Assignment $a) => Text::key($a->getNameInSheet()) === $key,
        ));

        return $slots ?: throw Impossible::translatable('“%name%” is no longer an unknown name in the schedule.', ['%name%' => $name]);
    }

    /** @param list<\App\Entity\Assignment> $slots */
    private function assign(\App\Entity\Person $person, array $slots, bool $withDuties = true): void
    {
        foreach ($slots as $assignment) {
            $assignment->recognize($person);
            if ($withDuties) {
                $person->addDuty($assignment->getDuty());
            } elseif (!$person->canTakeDuty($assignment->getDuty())) {
                $assignment->acceptWithoutDuty();
            }
        }
        $this->em->flush();
    }
}
