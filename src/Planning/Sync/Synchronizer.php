<?php

namespace App\Planning\Sync;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\SyncedCell;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Google\SheetsClient;
use App\Language\Impossible;
use App\Planning\Grid\ReadGrid;
use App\Planning\Grid\GridReader;
use App\Planning\Grid\Text;
use App\Entity\Duty;
use App\Planning\Status;
use App\Repository\AssignmentRepository;
use App\Repository\SyncedCellRepository;
use App\Repository\PersonRepository;
use App\Repository\DutyRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Two-way sync between a quarter's Sheet and the database.
 *
 * The Sheet holds the grid (who is placed where), the database everything
 * else. To know who changed what, the database keeps a copy of each cell as
 * it was at the last sync (SyncedCell):
 *
 * - Sheet → database: a cell that differs from its copy was changed by a
 *   coordinator; its names replace the database's assignments.
 * - database → Sheet: the agent writes a cell only if it is still identical
 *   to its copy. Otherwise the coordinator's change wins.
 */
final class Synchronizer
{
    public function __construct(
        private readonly SheetsClient $sheets,
        private readonly GridReader $reader,
        private readonly EntityManagerInterface $em,
        private readonly \App\Repository\SyncedCellRepository $cells,
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly \App\Repository\PersonRepository $people,
        private readonly \App\Repository\DutyRepository $duties,
        private readonly \App\Repository\QuarterRepository $quarters,
        private readonly KnownNotes $notes,
    ) {
    }

    /** Sheet → database. Nothing for an unlinked quarter. */
    public function pull(\App\Entity\Quarter $quarter): Report
    {
        $report = new Report();
        if (!$quarter->isLinked()) {
            return $report;
        }
        // On the first import, and as long as the database knows nobody, each
        // recognised person receives the role they hold.
        $report->firstSync = null === $quarter->getLastSync() || 0 === $this->people->count([]);
        $duties = $this->duties->inOrder();
        $grid = $this->reader->read($this->sheets->read($quarter->getSpreadsheetId()), $duties);

        // Two Sheets on the same dates would make two schedules and duplicate reminders.
        foreach ($this->quarters->findAll() as $other) {
            $common = array_intersect($grid->saturdays(), $other->getSaturdays());
            if ($other !== $quarter && [] !== $common) {
                throw Impossible::translatable('ses dates (dont le %date%) sont déjà celles du trimestre « %quarter% ». Un seul Google Sheet par période.', ['%date%' => self::readableDate(reset($common)), '%quarter%' => $other->getLabel()]);
            }
        }
        $quarter->setSaturdays($grid->saturdays());
        $quarter->setPrograms($grid->programs);

        foreach ($duties as $duty) {
            if (!isset($grid->rows[$duty->getKey()])) {
                $this->alert($quarter, $report, sprintf('La ligne « %s » est introuvable dans le Sheet.', $duty->getLabel()));
                continue;
            }
            // A position added afterwards is imported like a new quarter.
            $firstImport = $report->firstSync || 0 === $this->cells->count(['quarter' => $quarter, 'duty' => $duty]);
            foreach ($grid->saturdays() as $date) {
                ++$report->cellsRead;
                $text = $grid->text($duty, $date);
                $copy = $this->copy($quarter, $duty, $date);
                if (null !== $copy && $copy->getValue() === $text) {
                    continue;
                }
                // The column is the Saturday's; the assignment has the event's date.
                $this->apply($quarter, $duty, $duty->dateForSaturday($date), $this->dutyCells($text, $duty, $duties), $report, $firstImport);
                ($copy ?? $this->newCopy($quarter, $duty, $date))->setValue($text);
            }
        }

        $quarter->setLastSync(new \DateTimeImmutable());
        $this->em->flush();

        return $report;
    }

    /**
     * database → Sheet: replaces one person with another in a slot.
     *
     * Returns false, without writing anything, if a coordinator changed the
     * cell since the last sync: their change wins, and the database is
     * updated from the Sheet.
     */
    public function replace(\App\Entity\Assignment $assignment, \App\Entity\Person $replacement, Status $status = Status::Confirmed): bool
    {
        $quarter = $assignment->getQuarter();
        $duty = $assignment->getDuty();
        $date = $assignment->getDate()->format('Y-m-d');
        if (!$replacement->canTakeDuty($duty)) {
            throw Impossible::translatable('%name% n’a pas le rôle « %duty% ».', ['%name%' => $replacement->getName(), '%duty%' => $duty->getLabel()]);
        }
        if (!$quarter->isLinked()) {
            $assignment->assign($replacement, $replacement->getName(), \App\Entity\Assignment::BY_AGENT, $status);
            $this->em->flush();

            return true;
        }

        $duties = $this->duties->inOrder();
        $grid = $this->reader->read($this->sheets->read($quarter->getSpreadsheetId()), $duties);
        $saturday = $duty->saturdayOf($date);
        $text = $grid->text($duty, $saturday);
        $copy = $this->copy($quarter, $duty, $saturday);
        $a1 = $grid->a1($duty, $saturday);

        $names = array_map(fn (?string $n) => Text::name($n ?? ''), self::dutyNames($text, $duty, $duties));
        $index = array_search(Text::name($assignment->getNameInSheet()), $names, true);

        if (null === $a1 || null === $copy || $copy->getValue() !== $text || false === $index) {
            $this->em->persist(new \App\Entity\Alert($quarter, sprintf(
                'Le %s, %s : le Sheet a été modifié entre-temps, le remplacement de %s par %s n’a pas été écrit. La modification du Sheet est conservée.',
                self::readableDate($date), mb_strtolower($duty->getLabel()), $assignment->getNameInSheet(), $replacement->getName(),
            ), $duty));
            $this->em->flush();
            $this->pull($quarter);

            return false;
        }

        $group = self::group($duty, $duties);
        $rows = Text::bySlot($text, array_sum(array_map(fn (\App\Entity\Duty $r) => $r->getSlots(), $group)));
        $rows[$index] = $replacement->getName();
        $newText = Text::join($rows);

        $this->sheets->write($quarter->getSpreadsheetId(), $a1, $newText);
        foreach ($group as $r) {
            $this->copy($quarter, $r, $saturday)?->setValue($newText);
        }
        $assignment->assign($replacement, $replacement->getName(), \App\Entity\Assignment::BY_AGENT, $status);
        $this->em->flush();

        return true;
    }

    /**
     * database → Sheet: adds people to the free slots, in a single write.
     *
     * Rereads the Sheet first. A name already written is never replaced: a
     * person for whom no slot is left is left aside.
     *
     * @param array<string, array<int, list<\App\Entity\Person>>> $choices date => position id => people
     *
     * @return array{written: int, skipped: int}
     */
    public function fill(\App\Entity\Quarter $quarter, array $choices): array
    {
        if (!$quarter->isLinked()) {
            return $this->fillInDatabase($quarter, $choices);
        }
        $this->pull($quarter);
        $duties = $this->duties->inOrder();
        $grid = $this->reader->read($this->sheets->read($quarter->getSpreadsheetId()), $duties);
        $cells = $copies = $newOnes = [];
        $ignored = 0;
        foreach ($choices as $date => $byDuty) {
            foreach ($duties as $duty) {
                $group = self::group($duty, $duties);
                $requests = array_sum(array_map(fn (\App\Entity\Duty $r) => \count($byDuty[$r->getId()] ?? []), $group));
                // A shared cell is handled once, with its first position.
                if ($group[0] !== $duty || 0 === $requests) {
                    continue;
                }
                $saturday = $duty->saturdayOf($date);
                $a1 = $grid->a1($duty, $saturday);
                $text = $grid->text($duty, $saturday);
                if (null === $a1 || $this->copy($quarter, $duty, $saturday)?->getValue() !== $text) {
                    $ignored += $requests;
                    continue;
                }
                $box = [];
                $additions = [];
                foreach ($group as $r) {
                    $names = array_values(array_filter(self::dutyNames($text, $r, $duties), static fn (?string $n) => null !== $n));
                    foreach ($byDuty[$r->getId()] ?? [] as $person) {
                        if (\count($names) >= $r->getSlots() || \in_array($person->getName(), array_map([Text::class, 'name'], $names), true)) {
                            ++$ignored;
                            continue;
                        }
                        $additions[] = [$r, $date, \count(array_filter($names, [Text::class, 'isPerson'])), $person];
                        $names[] = $person->getName();
                    }
                    array_push($box, ...array_pad($names, $r->getSlots(), null));
                }
                if ([] === $additions) {
                    continue;
                }
                $cells[$a1] = self::cellText($box);
                array_push($newOnes, ...$additions);
                foreach ($group as $r) {
                    $copies[] = [$this->copy($quarter, $r, $saturday), $cells[$a1]];
                }
            }
        }
        if ([] === $cells) {
            return ['written' => 0, 'skipped' => $ignored];
        }

        $this->sheets->writeMany($quarter->getSpreadsheetId(), $cells);
        foreach ($copies as [$copy, $value]) {
            $copy?->setValue($value);
        }
        foreach ($newOnes as [$duty, $date, $position, $person]) {
            $assignment = new \App\Entity\Assignment($quarter, new \DateTimeImmutable($date), $duty, $position);
            $assignment->assign($person, $person->getName(), \App\Entity\Assignment::BY_AGENT);
            $this->em->persist($assignment);
        }
        $this->em->flush();

        return ['written' => \count($newOnes), 'skipped' => $ignored];
    }

    /**
     * Unlinked quarter: the free slots are filled in the database alone.
     *
     * @param array<string, array<int, list<\App\Entity\Person>>> $choices
     *
     * @return array{written: int, skipped: int}
     */
    private function fillInDatabase(\App\Entity\Quarter $quarter, array $choices): array
    {
        $duties = [];
        foreach ($this->duties->inOrder() as $duty) {
            $duties[$duty->getId()] = $duty;
        }
        $writtenOnes = $ignored = 0;
        foreach ($choices as $date => $byDuty) {
            foreach ($byDuty as $dutyId => $people) {
                $duty = $duties[$dutyId] ?? null;
                if (null === $duty) {
                    $ignored += \count($people);
                    continue;
                }
                $slots = $this->assignments->findBy(['quarter' => $quarter, 'date' => new \DateTimeImmutable($date), 'duty' => $duty]);
                $names = array_map(fn (\App\Entity\Assignment $a) => Text::name($a->getNameInSheet()), $slots);
                $position = [] === $slots ? 0 : max(array_map(fn (\App\Entity\Assignment $a) => $a->getPosition(), $slots)) + 1;
                foreach ($people as $person) {
                    if (\count($names) >= $duty->getSlots() || \in_array($person->getName(), $names, true)) {
                        ++$ignored;
                        continue;
                    }
                    $assignment = new \App\Entity\Assignment($quarter, new \DateTimeImmutable($date), $duty, $position++);
                    $assignment->assign($person, $person->getName(), \App\Entity\Assignment::BY_AGENT);
                    $this->em->persist($assignment);
                    $names[] = $person->getName();
                    ++$writtenOnes;
                }
            }
        }
        $this->em->flush();

        return ['written' => $writtenOnes, 'skipped' => $ignored];
    }

    /**
     * Without a useless dash at the end, unless it prevents a compound first
     * name alone in the cell from being reread as two people.
     *
     * @param list<?string> $names one per slot
     */
    private static function cellText(array $names): string
    {
        $shortOnes = $names;
        while ([] !== $shortOnes && null === end($shortOnes)) {
            array_pop($shortOnes);
        }
        $text = Text::join($shortOnes);

        return Text::bySlot($text, \count($names)) === $shortOnes ? $text : Text::join($names);
    }

    /**
     * The names of a cell that go to a position. When several positions have
     * the same row, each takes its slots in display order; the last one also
     * takes the extra names.
     *
     * @param list<\App\Entity\Duty> $duties in display order
     *
     * @return array<int, ?string> rank in the cell => name
     */
    private static function dutyNames(string $text, \App\Entity\Duty $duty, array $duties): array
    {
        $group = self::group($duty, $duties);
        $start = 0;
        foreach ($group as $other) {
            if ($other === $duty) {
                break;
            }
            $start += $other->getSlots();
        }
        $total = array_sum(array_map(fn (\App\Entity\Duty $r) => $r->getSlots(), $group));

        return \array_slice(Text::bySlot($text, $total), $start, $duty === end($group) ? null : $duty->getSlots(), true);
    }

    /**
     * A position's cells on import: [text, is a note]. A cell that overflows
     * (more pieces than slots) and holds a note, like an assembly written on
     * several lines, becomes a single note for each position of the row.
     * Otherwise, each piece is a person or a note.
     *
     * @param list<\App\Entity\Duty> $duties
     *
     * @return array<int, array{string, bool}|null>
     */
    private function dutyCells(string $text, \App\Entity\Duty $duty, array $duties): array
    {
        $group = self::group($duty, $duties);
        $total = array_sum(array_map(fn (\App\Entity\Duty $r) => $r->getSlots(), $group));
        $parts = array_values(array_filter(Text::bySlot($text, $total), static fn (?string $m) => null !== $m));
        if (\count($parts) > $total && [] !== array_filter($parts, fn (string $m) => null === $this->findPerson($m) && $this->notes->isNote($m))) {
            return [0 => [Text::note($text), true]];
        }

        return array_map(fn (?string $m) => null === $m ? null : [$m, null === $this->findPerson($m) && $this->notes->isNote($m)], self::dutyNames($text, $duty, $duties));
    }

    /**
     * @param list<\App\Entity\Duty> $duties
     *
     * @return list<\App\Entity\Duty> the positions that share the same row
     */
    private static function group(\App\Entity\Duty $duty, array $duties): array
    {
        return array_values(array_filter($duties, fn (\App\Entity\Duty $r) => $r->sharesItsRowWith($duty)));
    }

    /** @param array<int, array{string, bool}|null> $boxes */
    private function apply(\App\Entity\Quarter $quarter, \App\Entity\Duty $duty, string $date, array $boxes, Report $report, bool $firstImport): void
    {
        // A formula error ("#REF!") is neither a person nor a note.
        $boxes = array_values(array_filter($boxes, static fn (?array $c) => null !== $c && !str_starts_with(trim($c[0]), '#')));
        $names = array_map(static fn (array $c) => $c[1] ? Text::note($c[0]) : Text::name($c[0]), $boxes);
        $isNote = array_map(static fn (array $c) => $c[1], $boxes);
        $existingOnes = $this->assignments->findBy(
            ['quarter' => $quarter, 'duty' => $duty, 'date' => new \DateTimeImmutable($date)],
            ['position' => 'ASC'],
        );
        $byPosition = [];
        foreach ($existingOnes as $a) {
            $byPosition[$a->getPosition()] = $a;
        }

        $positions = max(\count($names), \count($byPosition) ? max(array_keys($byPosition)) + 1 : 0);
        for ($p = 0; $p < $positions; ++$p) {
            $name = $names[$p] ?? null;
            $assignment = $byPosition[$p] ?? null;
            $before = $assignment?->getNameInSheet();
            if (null === $assignment && null === $name) {
                continue;
            }
            $note = $isNote[$p] ?? false;
            if (null !== $assignment && null !== $name && Text::name($before) === Text::name($name) && $assignment->isNote() === $note) {
                continue;
            }
            if (!$firstImport) {
                $report->changes[] = new Change($date, $duty, $before, $name);
            }
            if (null === $name) {
                $this->em->remove($assignment);
                continue;
            }
            if (null === $assignment) {
                $assignment = new \App\Entity\Assignment($quarter, new \DateTimeImmutable($date), $duty, $p);
                $this->em->persist($assignment);
            }
            if ($note) {
                $assignment->setNote($name);
            } else {
                $assignment->assign($this->person($name, $duty, $quarter, $date, $report, $firstImport), $name, \App\Entity\Assignment::BY_SHEET);
            }
        }
    }

    /**
     * Only people already known to germ are placed; an unknown name is
     * reported, never made up. On the first import of a quarter or a position,
     * each recognised person receives the role they hold; afterwards, a person
     * placed without the role is reported.
     */
    private function person(string $name, \App\Entity\Duty $duty, \App\Entity\Quarter $quarter, string $date, Report $report, bool $firstImport): ?\App\Entity\Person
    {
        // The Sheet never creates a person: it also holds notes and
        // times. An unknown name goes into "To check", to create or to set aside.
        $person = $this->findPerson($name);
        if (null === $person) {
            // No alert in the database: the Schedule page offers to create the person or
            // to link them, as long as the slot has nobody (see UnknownNames).
            $report->alerts[] = sprintf(
                'Le %s, %s : « %s » ne correspond à personne de connu.',
                self::readableDate($date), mb_strtolower($duty->getLabel()), $name,
            );

            return null;
        }
        if ($firstImport) {
            $person->addDuty($duty);
        } elseif (!$person->canTakeDuty($duty)) {
            // As for an unknown name, the Schedule page suggests what to do (see MissingDuties).
            $report->alerts[] = sprintf(
                'Le %s, %s : %s n’a pas ce rôle.',
                self::readableDate($date), mb_strtolower($duty->getLabel()), $person->getName(),
            );
        }
        $person->addAlias($name);

        return $person;
    }

    private function findPerson(string $name): ?\App\Entity\Person
    {
        // The people created during this sync are not in the database yet.
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof \App\Entity\Person && $entity->answersTo($name)) {
                return $entity;
            }
        }
        foreach ($this->people->findAll() as $p) {
            if ($p->answersTo($name)) {
                return $p;
            }
        }

        return null;
    }

    private function copy(\App\Entity\Quarter $quarter, \App\Entity\Duty $duty, string $date): ?\App\Entity\SyncedCell
    {
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof \App\Entity\SyncedCell && $entity->matches($quarter, $duty, $date)) {
                return $entity;
            }
        }

        return $this->cells->findOneBy(['quarter' => $quarter, 'duty' => $duty, 'date' => new \DateTimeImmutable($date)]);
    }

    private function newCopy(\App\Entity\Quarter $quarter, \App\Entity\Duty $duty, string $date): \App\Entity\SyncedCell
    {
        $copy = new \App\Entity\SyncedCell($quarter, $duty, new \DateTimeImmutable($date));
        $this->em->persist($copy);

        return $copy;
    }

    private function alert(\App\Entity\Quarter $quarter, Report $report, string $message): void
    {
        $report->alerts[] = $message;
        $this->em->persist(new \App\Entity\Alert($quarter, $message));
    }

    /** "samedi 2 janv."; another interface language for a page (the assistant's messages are in French). */
    public static function readableDate(string $date, string $language = 'fr'): string
    {
        if ('fr' !== $language) {
            return \App\Language\Dates::day($date, $language);
        }
        static $month = ['', 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
        $d = new \DateTimeImmutable($date);

        static $days = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];

        return sprintf('%s %d %s', $days[(int) $d->format('w')], (int) $d->format('j'), $month[(int) $d->format('n')]);
    }
}
