<?php

namespace App\Planning\Insight;

use App\Entity\Assignment;
use App\Entity\Duty;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Planning\Availability\Availabilities;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Planning\Status;
use Doctrine\ORM\EntityManagerInterface;

/**
 * How the services of a quarter are shared out: for each person who can hold one of the positions,
 * how many services, on which positions, against how many Saturdays they said they were available.
 * Shows who carries too much and who is never called.
 */
final class Balance
{
    public const OVERLOADED = 'overloaded';
    public const NEVER_CALLED = 'never_called';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Availabilities $availabilities,
        private readonly QuarterGenerator $generator,
    ) {
    }

    /**
     * @param list<Duty> $duties the positions looked at (a department's, or all)
     *
     * @return array{rows: list<array{person: Person, total: int, byDuty: array<int, int>, before: int, available: ?int, flag: ?string}>, average: float, saturdays: int}
     */
    public function of(Quarter $quarter, array $duties): array
    {
        $dutyIds = array_map(static fn (Duty $d) => $d->getId(), $duties);
        $saturdays = $quarter->getSaturdays();
        $period = [] === $saturdays ? null : QuarterPeriod::containing($saturdays[0]);

        $people = [];
        foreach ($this->em->getRepository(Person::class)->findBy([], ['name' => 'ASC']) as $person) {
            foreach ($duties as $duty) {
                if ($person->canHold($duty)) {
                    $people[$person->getId()] = $person;
                    break;
                }
            }
        }
        $count = self::count($this->em->getRepository(Assignment::class)->findBy(['quarter' => $quarter]), $dutyIds);
        // Who served, even without the position any more (the Sheet may say so).
        foreach ($count as $id => $c) {
            $people[$id] ??= $c['person'];
        }
        $previous = null === $period ? null : $this->generator->quarterOf($period->previous());
        $before = null === $previous ? [] : self::count($this->em->getRepository(Assignment::class)->findBy(['quarter' => $previous]), $dutyIds);
        $replies = null === $period ? [] : $this->availabilities->responsesFor($period);

        $rows = [];
        foreach ($people as $id => $person) {
            $reply = $replies[$id] ?? null;
            $rows[] = [
                'person' => $person,
                'total' => $count[$id]['total'] ?? 0,
                'byDuty' => $count[$id]['byDuty'] ?? [],
                'before' => $before[$id]['total'] ?? 0,
                // null: no answer, so available every Saturday for the filling.
                'available' => null === $reply ? null : \count(array_filter($saturdays, static fn (string $s) => $reply->isAvailable($s))),
                'flag' => null,
            ];
        }
        $total = array_sum(array_column($rows, 'total'));
        $average = [] === $rows ? 0.0 : $total / \count($rows);
        foreach ($rows as &$row) {
            $row['flag'] = match (true) {
                // Well above the others: at least two more than the average, and half as many again.
                $row['total'] >= max($average + 2, $average * 1.5) && $row['total'] > 0 => self::OVERLOADED,
                0 === $row['total'] && 0 !== $row['available'] && $total > 0 => self::NEVER_CALLED,
                default => null,
            };
        }
        unset($row);
        usort($rows, static fn (array $a, array $b) => [$b['total'], $a['person']->getName()] <=> [$a['total'], $b['person']->getName()]);

        return ['rows' => $rows, 'average' => $average, 'saturdays' => \count($saturdays)];
    }

    /**
     * @param list<Assignment> $assignments
     * @param list<?int>       $dutyIds
     *
     * @return array<int, array{person: Person, total: int, byDuty: array<int, int>}>
     */
    private static function count(array $assignments, array $dutyIds): array
    {
        $count = [];
        foreach ($assignments as $a) {
            $person = $a->getPerson();
            if (null === $person || $a->isNote() || Status::Refused === $a->getStatus() || !\in_array($a->getDuty()->getId(), $dutyIds, true)) {
                continue;
            }
            $id = (int) $person->getId();
            $count[$id] ??= ['person' => $person, 'total' => 0, 'byDuty' => []];
            ++$count[$id]['total'];
            $count[$id]['byDuty'][(int) $a->getDuty()->getId()] = ($count[$id]['byDuty'][(int) $a->getDuty()->getId()] ?? 0) + 1;
        }

        return $count;
    }
}
