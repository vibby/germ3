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
 * Synchronisation dans les deux sens entre le Sheet d'un trimestre et la base.
 *
 * Le Sheet détient la grille (qui est placé où), la base tout le reste. Pour
 * savoir qui a modifié quoi, la base garde une copie de chaque cellule telle
 * qu'elle était à la dernière synchronisation (CelluleSynchronisee) :
 *
 * - Sheet → base : une cellule différente de sa copie a été modifiée par un
 *   responsable ; ses noms remplacent les affectations de la base.
 * - base → Sheet : l'agent n'écrit une cellule que si elle est encore
 *   identique à sa copie. Sinon la modification du responsable l'emporte.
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

    /** Sheet → base. Rien pour un trimestre délié. */
    public function pull(\App\Entity\Quarter $quarter): Report
    {
        $report = new Report();
        if (!$quarter->isLinked()) {
            return $report;
        }
        // Au premier import, et tant que la base ne connaît personne, chaque
        // personne reconnue reçoit le rôle qu'elle tient.
        $report->firstSync = null === $quarter->getLastSync() || 0 === $this->people->count([]);
        $duties = $this->duties->inOrder();
        $grid = $this->reader->read($this->sheets->read($quarter->getSpreadsheetId()), $duties);

        // Deux Sheets sur les mêmes dates feraient deux plannings et des rappels en double.
        foreach ($this->quarters->findAll() as $other) {
            $common = array_intersect($grid->saturdays(), $other->getSaturdays());
            if ($other !== $quarter && [] !== $common) {
                throw Impossible::translatable('ses dates (dont le %date%) sont déjà celles du trimestre « %trimestre% ». Un seul Google Sheet par période.', ['%date%' => self::readableDate(reset($common)), '%trimestre%' => $other->getLabel()]);
            }
        }
        $quarter->setSaturdays($grid->saturdays());
        $quarter->setPrograms($grid->programs);

        foreach ($duties as $duty) {
            if (!isset($grid->rows[$duty->getKey()])) {
                $this->alert($quarter, $report, sprintf('La ligne « %s » est introuvable dans le Sheet.', $duty->getLabel()));
                continue;
            }
            // Un poste ajouté après coup est importé comme un nouveau trimestre.
            $firstImport = $report->firstSync || 0 === $this->cells->count(['quarter' => $quarter, 'duty' => $duty]);
            foreach ($grid->saturdays() as $date) {
                ++$report->cellsRead;
                $text = $grid->text($duty, $date);
                $copy = $this->copy($quarter, $duty, $date);
                if (null !== $copy && $copy->getValue() === $text) {
                    continue;
                }
                // La colonne est celle du samedi ; l'affectation a la date de l'événement.
                $this->apply($quarter, $duty, $duty->dateForSaturday($date), $this->dutyCells($text, $duty, $duties), $report, $firstImport);
                ($copy ?? $this->newCopy($quarter, $duty, $date))->setValue($text);
            }
        }

        $quarter->setLastSync(new \DateTimeImmutable());
        $this->em->flush();

        return $report;
    }

    /**
     * base → Sheet : remplace une personne par une autre sur une place.
     *
     * Renvoie false, sans rien écrire, si un responsable a modifié la cellule
     * depuis la dernière synchronisation : sa modification l'emporte, et la
     * base est remise à jour depuis le Sheet.
     */
    public function replace(\App\Entity\Assignment $assignment, \App\Entity\Person $replacement, Status $status = Status::Confirmed): bool
    {
        $quarter = $assignment->getQuarter();
        $duty = $assignment->getDuty();
        $date = $assignment->getDate()->format('Y-m-d');
        if (!$replacement->canTakeDuty($duty)) {
            throw Impossible::translatable('%nom% n’a pas le rôle « %poste% ».', ['%nom%' => $replacement->getName(), '%poste%' => $duty->getLabel()]);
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
        $rows = Text::bySlot($text, array_sum(array_map(fn (\App\Entity\Duty $r) => $r->getPlaces(), $group)));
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
     * base → Sheet : ajoute des personnes aux places libres, en une seule écriture.
     *
     * Relit d'abord le Sheet. Un nom déjà écrit n'est jamais remplacé : une
     * personne pour qui il ne reste plus de place est laissée de côté.
     *
     * @param array<string, array<int, list<\App\Entity\Person>>> $choices date => identifiant de poste => personnes
     *
     * @return array{ecrites: int, ignorees: int}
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
                // Une case partagée est traitée une fois, avec son premier poste.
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
                        if (\count($names) >= $r->getPlaces() || \in_array($person->getName(), array_map([Text::class, 'name'], $names), true)) {
                            ++$ignored;
                            continue;
                        }
                        $additions[] = [$r, $date, \count(array_filter($names, [Text::class, 'isPerson'])), $person];
                        $names[] = $person->getName();
                    }
                    array_push($box, ...array_pad($names, $r->getPlaces(), null));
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
            return ['ecrites' => 0, 'ignorees' => $ignored];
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

        return ['ecrites' => \count($newOnes), 'ignorees' => $ignored];
    }

    /**
     * Trimestre délié : les places libres sont remplies dans la base seule.
     *
     * @param array<string, array<int, list<\App\Entity\Person>>> $choices
     *
     * @return array{ecrites: int, ignorees: int}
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
                    if (\count($names) >= $duty->getPlaces() || \in_array($person->getName(), $names, true)) {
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

        return ['ecrites' => $writtenOnes, 'ignorees' => $ignored];
    }

    /**
     * Sans tiret inutile à la fin, sauf s'il évite qu'un prénom composé seul
     * dans la case soit relu comme deux personnes.
     *
     * @param list<?string> $names un par place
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
     * Les noms d'une case qui reviennent à un poste. Quand plusieurs postes ont la
     * même ligne, chacun prend ses places dans l'ordre d'affichage ; le dernier
     * prend aussi les noms en trop.
     *
     * @param list<\App\Entity\Duty> $duties dans l'ordre d'affichage
     *
     * @return array<int, ?string> rang dans la case => nom
     */
    private static function dutyNames(string $text, \App\Entity\Duty $duty, array $duties): array
    {
        $group = self::group($duty, $duties);
        $start = 0;
        foreach ($group as $other) {
            if ($other === $duty) {
                break;
            }
            $start += $other->getPlaces();
        }
        $total = array_sum(array_map(fn (\App\Entity\Duty $r) => $r->getPlaces(), $group));

        return \array_slice(Text::bySlot($text, $total), $start, $duty === end($group) ? null : $duty->getPlaces(), true);
    }

    /**
     * Les cases d'un poste à l'import : [texte, est une note]. Une case qui déborde
     * (plus de morceaux que de places) et contient une note, comme une assemblée
     * écrite sur plusieurs lignes, devient une seule note pour chaque poste de
     * la ligne. Sinon, chaque morceau est une personne ou une note.
     *
     * @param list<\App\Entity\Duty> $duties
     *
     * @return array<int, array{string, bool}|null>
     */
    private function dutyCells(string $text, \App\Entity\Duty $duty, array $duties): array
    {
        $group = self::group($duty, $duties);
        $total = array_sum(array_map(fn (\App\Entity\Duty $r) => $r->getPlaces(), $group));
        $parts = array_values(array_filter(Text::bySlot($text, $total), static fn (?string $m) => null !== $m));
        if (\count($parts) > $total && [] !== array_filter($parts, fn (string $m) => null === $this->findPerson($m) && $this->notes->isNote($m))) {
            return [0 => [Text::note($text), true]];
        }

        return array_map(fn (?string $m) => null === $m ? null : [$m, null === $this->findPerson($m) && $this->notes->isNote($m)], self::dutyNames($text, $duty, $duties));
    }

    /**
     * @param list<\App\Entity\Duty> $duties
     *
     * @return list<\App\Entity\Duty> les postes qui se partagent la même ligne
     */
    private static function group(\App\Entity\Duty $duty, array $duties): array
    {
        return array_values(array_filter($duties, fn (\App\Entity\Duty $r) => $r->sharesItsRowWith($duty)));
    }

    /** @param array<int, array{string, bool}|null> $boxes */
    private function apply(\App\Entity\Quarter $quarter, \App\Entity\Duty $duty, string $date, array $boxes, Report $report, bool $firstImport): void
    {
        // Une erreur de formule (« #REF! ») n'est ni une personne ni une note.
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
     * Seules les personnes déjà connues de germ sont placées ; un nom inconnu est
     * signalé, jamais inventé. Au premier import d'un trimestre ou d'un poste,
     * chaque personne reconnue reçoit le rôle qu'elle tient ; ensuite, une
     * personne placée sans avoir le rôle est signalée.
     */
    private function person(string $name, \App\Entity\Duty $duty, \App\Entity\Quarter $quarter, string $date, Report $report, bool $firstImport): ?\App\Entity\Person
    {
        // Le Sheet ne crée jamais de personne : il contient aussi des notes et des
        // horaires. Un nom inconnu va dans « À vérifier », à créer ou à écarter.
        $person = $this->findPerson($name);
        if (null === $person) {
            // Pas d'alerte en base : la page Planning propose de créer la personne ou
            // de l'associer, tant que la place n'a personne (voir NomsInconnus).
            $report->alerts[] = sprintf(
                'Le %s, %s : « %s » ne correspond à personne de connu.',
                self::readableDate($date), mb_strtolower($duty->getLabel()), $name,
            );

            return null;
        }
        if ($firstImport) {
            $person->addDuty($duty);
        } elseif (!$person->canTakeDuty($duty)) {
            // Comme pour un nom inconnu, la page Planning propose quoi faire (voir PostesManquants).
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
        // Les personnes créées pendant cette synchronisation ne sont pas encore en base.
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

    /** « samedi 2 janv. » ; une autre langue de l'interface pour une page (les messages de l'assistant sont en français). */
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
