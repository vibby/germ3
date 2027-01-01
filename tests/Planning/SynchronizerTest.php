<?php

namespace App\Tests\Planning;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SynchronizerTest extends KernelTestCase
{
    use EmptyDatabase;

    private const ID = 'sheet-de-test-0000000000';

    private EntityManagerInterface $em;
    private FakeSheets $sheets;
    private Synchronizer $sync;
    private \App\Entity\Quarter $quarter;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->knowVolunteers($this->em);
        $this->sheets = $c->get(FakeSheets::class);
        $this->sheets->files[self::ID] = FakeSheets::schedule();
        $this->sync = $c->get(Synchronizer::class);
        $this->quarter = new \App\Entity\Quarter('Janvier – mars 2027', self::ID);
        $this->em->persist($this->quarter);
        $this->em->flush();
    }

    /** @return array<string, list<string>> "date poste" => noms par position */
    private function scheduleInDatabase(): array
    {
        $this->em->clear();
        $result = [];
        foreach ($this->em->getRepository(\App\Entity\Assignment::class)->findBy([], ['date' => 'ASC', 'position' => 'ASC']) as $a) {
            $result[$a->getDate()->format('Y-m-d').' '.$a->getDuty()->getKey()][] = $a->getPerson()?->getName() ?? '?'.$a->getNameInSheet();
        }
        ksort($result);

        return $result;
    }

    private function alerts(): array
    {
        return array_map(fn (\App\Entity\Alert $a) => $a->getMessage(), $this->em->getRepository(\App\Entity\Alert::class)->findAll());
    }

    public function testFirstSyncImportsTheGridAndGivesRoles(): void
    {
        $report = $this->sync->pull($this->quarter);

        self::assertTrue($report->firstSync);
        self::assertSame([], $report->changes);
        self::assertSame([
            '2027-01-02 diaporama' => ['FÉLIX'],
            '2027-01-02 sonorisation' => ['IRIS', 'JULES'],
            '2027-01-02 video' => ['GASPARD'],
            '2027-01-09 diaporama' => ['HUGO'],
            '2027-01-09 sonorisation' => ['JULES', 'KARL'],
            '2027-01-16 diaporama' => ['GASPARD'],
            '2027-01-16 sonorisation' => ['IRIS', 'HUGO'],
            '2027-01-16 video' => ['FÉLIX'],
        ], $this->scheduleInDatabase());

        $hugo = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'HUGO']);
        self::assertEqualsCanonicalizing(['Diaporama', 'Sonorisation'], array_map(fn (\App\Entity\Role $r) => $r->getLabel(), $hugo->getRoles()));
        // Cleaning is not part of V1.
        self::assertSame([], $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'ALINE'])->getRoles());

        $quarter = $this->em->find(\App\Entity\Quarter::class, $this->quarter->getId());
        self::assertSame(['2027-01-09' => ['retraite'], '2027-01-16' => ['sainte_cene']], $quarter->getPrograms());
        self::assertNotNull($quarter->getLastSync());
    }

    public function testSecondSyncWithoutChangeDoesNothing(): void
    {
        $this->sync->pull($this->quarter);
        $report = $this->sync->pull($this->em->find(\App\Entity\Quarter::class, $this->quarter->getId()));

        self::assertSame([], $report->changes);
        self::assertSame([], $this->alerts());
    }

    public function testACoordinatorsChangeInTheSheet(): void
    {
        $this->sync->pull($this->quarter);
        $this->sheets->type(self::ID, 'D9', "JULES\nIRIS");

        $report = $this->sync->pull($this->em->find(\App\Entity\Quarter::class, $this->quarter->getId()));

        self::assertCount(1, $report->changes);
        self::assertSame('2027-01-09', $report->changes[0]->date);
        self::assertSame('sonorisation', $report->changes[0]->duty->getKey());
        self::assertSame('KARL', $report->changes[0]->before);
        self::assertSame('IRIS', $report->changes[0]->after);
        self::assertSame(['JULES', 'IRIS'], $this->scheduleInDatabase()['2027-01-09 sonorisation']);
    }

    public function testANameLessFreesTheSlot(): void
    {
        $this->sync->pull($this->quarter);
        $this->sheets->type(self::ID, 'C9', 'IRIS');

        $report = $this->sync->pull($this->em->find(\App\Entity\Quarter::class, $this->quarter->getId()));

        self::assertSame('JULES', $report->changes[0]->before);
        self::assertNull($report->changes[0]->after);
        self::assertSame(['IRIS'], $this->scheduleInDatabase()['2027-01-02 sonorisation']);
    }

    public function testUnknownNameAfterTheFirstSyncIsFlagged(): void
    {
        $this->sync->pull($this->quarter);
        $this->sheets->type(self::ID, 'D8', "HUGO\nZOÉ");

        $report = $this->sync->pull($this->em->find(\App\Entity\Quarter::class, $this->quarter->getId()));

        self::assertCount(1, $report->alerts);
        self::assertStringContainsString('« ZOÉ » ne correspond à personne', $report->alerts[0]);
        self::assertSame([], $this->alerts());
        self::assertSame(['?ZOÉ'], $this->scheduleInDatabase()['2027-01-09 video']);
        self::assertNull($this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'ZOÉ']));
    }

    public function testAProgrammeInACellIsANote(): void
    {
        $this->sync->pull($this->quarter);
        $this->sheets->type(self::ID, 'D9', "Baptême\nJULES");

        $report = $this->sync->pull($this->em->find(\App\Entity\Quarter::class, $this->quarter->getId()));

        self::assertSame([], $report->alerts);
        $slots = $this->em->getRepository(\App\Entity\Assignment::class)->findBy(['date' => new \DateTimeImmutable('2027-01-09'), 'position' => 0]);
        $soundDuty = array_values(array_filter($slots, fn (\App\Entity\Assignment $a) => 'sonorisation' === $a->getDuty()->getKey()))[0];
        self::assertTrue($soundDuty->isNote());
        self::assertSame('Baptême', $soundDuty->getNameInSheet());
        self::assertNull($soundDuty->getPerson());
        self::assertSame(['?Baptême', 'JULES'], $this->scheduleInDatabase()['2027-01-09 sonorisation']);
    }

    public function testAnOverflowingCellWithANoteBecomesASingleNote(): void
    {
        $this->sync->pull($this->quarter);
        // A cell merged over the slides and video rows, written on several lines.
        $this->sheets->type(self::ID, 'D8', "Assemblée\nrégionale\nOuest\nà\nRennes");

        $report = $this->sync->pull($this->em->find(\App\Entity\Quarter::class, $this->quarter->getId()));

        self::assertSame([], $report->alerts);
        $schedule = $this->scheduleInDatabase();
        self::assertSame(['?Assemblée régionale Ouest à Rennes'], $schedule['2027-01-09 diaporama']);
        self::assertSame(['?Assemblée régionale Ouest à Rennes'], $schedule['2027-01-09 video']);
    }

    public function testANameFollowedByItsChurchInBrackets(): void
    {
        $this->sync->pull($this->quarter);
        $this->sheets->type(self::ID, 'D9', "JULES\n(Plessé)\nIRIS");

        $report = $this->sync->pull($this->em->find(\App\Entity\Quarter::class, $this->quarter->getId()));

        self::assertSame([], $report->alerts);
        self::assertSame(['JULES', 'IRIS'], $this->scheduleInDatabase()['2027-01-09 sonorisation']);
    }

    public function testOnFirstImportAnUnknownNameIsNeverCreated(): void
    {
        $this->sheets->type(self::ID, 'D9', "JULES P.\nJULES G.");
        $this->sheets->type(self::ID, 'D8', "HUGO\nGASPAR");
        $people = $this->em->getRepository(\App\Entity\Person::class)->count([]);

        $report = $this->sync->pull($this->quarter);

        self::assertTrue($report->firstSync);
        self::assertCount(3, $report->alerts);
        self::assertStringContainsString('« JULES P. »', $report->alerts[0]);
        $schedule = $this->scheduleInDatabase();
        self::assertSame(['?GASPAR'], $schedule['2027-01-09 video']);
        // Two different initials: it is not Jules.
        self::assertSame(['?JULES P.', '?JULES G.'], $schedule['2027-01-09 sonorisation']);
        self::assertSame($people, $this->em->getRepository(\App\Entity\Person::class)->count([]));
    }

    public function testAVariantWithoutAccentsIsTheSamePerson(): void
    {
        $this->sync->pull($this->quarter);

        $felix = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'FÉLIX']);
        self::assertSame('FÉLIX', $felix->getName());
        self::assertSame(['FELIX'], $felix->getAlias());
        self::assertCount(1, array_filter(
            $this->em->getRepository(\App\Entity\Person::class)->findAll(),
            fn (\App\Entity\Person $p) => $p->answersTo('Felix'),
        ));
    }

    public function testAnAliasIsRecognised(): void
    {
        $this->sync->pull($this->quarter);
        $felix = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'FÉLIX']);
        $felix->addAlias('Féfé');
        $this->em->flush();
        $this->sheets->type(self::ID, 'D8', "HUGO\nFéfé");

        $this->sync->pull($this->em->find(\App\Entity\Quarter::class, $this->quarter->getId()));

        self::assertSame(['FÉLIX'], $this->scheduleInDatabase()['2027-01-09 video']);
        self::assertSame([], $this->alerts());
    }

    public function testTheAgentReplacesInTheSheetWhenNobodyTouchedIt(): void
    {
        $this->sync->pull($this->quarter);
        $karl = $this->findAssignment('2027-01-09', 'sonorisation', 1);
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);

        self::assertTrue($this->sync->replace($karl, $iris));

        self::assertSame([[self::ID, 'D9', "JULES\nIRIS"]], $this->sheets->writes);
        $this->em->clear();
        $assignment = $this->findAssignment('2027-01-09', 'sonorisation', 1);
        self::assertSame('IRIS', $assignment->getPerson()->getName());
        self::assertSame(Status::Confirmed, $assignment->getStatus());
        self::assertSame(\App\Entity\Assignment::BY_AGENT, $assignment->getModifiedBy());

        // The next sync does not see its own writing as a change.
        $report = $this->sync->pull($this->em->find(\App\Entity\Quarter::class, $this->quarter->getId()));
        self::assertSame([], $report->changes);
    }

    public function testConflictTheCoordinatorsChangeWins(): void
    {
        $this->sync->pull($this->quarter);
        $karl = $this->findAssignment('2027-01-09', 'sonorisation', 1);
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        // Meanwhile, a coordinator has already put Hugo in Karl's place.
        $this->sheets->type(self::ID, 'D9', "JULES\nHUGO");

        self::assertFalse($this->sync->replace($karl, $iris));

        self::assertSame([], $this->sheets->writes);
        self::assertSame(['JULES', 'HUGO'], $this->scheduleInDatabase()['2027-01-09 sonorisation']);
        self::assertStringContainsString('le Sheet a été modifié entre-temps', $this->alerts()[0]);
    }

    public function testAPersonWithoutTheDutyIsFlaggedAndCannotReplace(): void
    {
        $this->sync->pull($this->quarter);
        // Gaspard only does projection.
        $this->sheets->type(self::ID, 'D9', "JULES\nGASPARD");

        $report = $this->sync->pull($this->quarter);

        self::assertStringContainsString('GASPARD n’a pas ce rôle', $report->alerts[0]);
        self::assertSame(['JULES', 'GASPARD'], $this->scheduleInDatabase()['2027-01-09 sonorisation']);

        $jules = $this->findAssignment('2027-01-09', 'sonorisation', 0);
        $gaspard = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'GASPARD']);
        $this->expectException(\DomainException::class);
        $this->sync->replace($jules, $gaspard);
    }

    public function testADashLeavesSlidesFree(): void
    {
        $this->sync->pull($this->quarter);
        $this->sheets->type(self::ID, 'C8', "-\nGASPARD");

        $report = $this->sync->pull($this->quarter);

        self::assertCount(1, $report->changes);
        $schedule = $this->scheduleInDatabase();
        self::assertArrayNotHasKey('2027-01-02 diaporama', $schedule);
        self::assertSame(['GASPARD'], $schedule['2027-01-02 video']);
    }

    public function testReplacingInASharedCellKeepsTheOtherDuty(): void
    {
        $this->sync->pull($this->quarter);
        $people = $this->em->getRepository(\App\Entity\Person::class);

        self::assertTrue($this->sync->replace($this->findAssignment('2027-01-02', 'video', 0), $people->findOneBy(['name' => 'FÉLIX'])));
        // The cell changed, but not by a coordinator's hand: no conflict for the other duty.
        self::assertTrue($this->sync->replace($this->findAssignment('2027-01-02', 'diaporama', 0), $people->findOneBy(['name' => 'HUGO'])));

        self::assertSame([[self::ID, 'C8', "FÉLIX\nFÉLIX"], [self::ID, 'C8', "HUGO\nFÉLIX"]], $this->sheets->writes);
        self::assertSame([], $this->sync->pull($this->quarter)->changes);
    }

    private function findAssignment(string $date, string $duty, int $position): \App\Entity\Assignment
    {
        return $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy([
            'date' => new \DateTimeImmutable($date), 'duty' => $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => $duty]), 'position' => $position,
        ]);
    }
}
