<?php

namespace App\Planning\Insight;

use App\Entity\Assignment;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The schedule as a table to print or to share: one row per week, one column per position, first
 * names only in the cells. A withdrawn person leaves the place empty.
 */
final class ScheduleTable
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @param list<Duty> $duties the columns, in order
     * @param ?string    $from   first Saturday shown (Y-m-d), or all
     * @param ?string    $month  only the weeks whose Saturday is in this month (Y-m)
     *
     * @return array{events: list<array{label: string, time: ?string, span: int}>, duties: list<Duty>, rows: list<array{saturday: string, date: string, cells: list<list<string>>}>}
     */
    public function of(Quarter $quarter, array $duties, string $language, ?string $from = null, ?string $month = null): array
    {
        $slots = [];
        foreach ($this->em->getRepository(Assignment::class)->findBy(['quarter' => $quarter]) as $a) {
            $slots[$a->getDate()->format('Y-m-d')][$a->getDuty()->getId()][$a->getPosition()] = $a;
        }
        $events = [];
        foreach ($duties as $duty) {
            $event = $duty->getEvent();
            $key = (int) $event->getId();
            $events[$key] ??= ['label' => $event->getLabel(), 'time' => $event->getTime(), 'span' => 0];
            ++$events[$key]['span'];
        }
        $rows = [];
        foreach ($quarter->getSaturdays() as $saturday) {
            if ((null !== $from && $saturday < $from) || (null !== $month && !str_starts_with($saturday, $month))) {
                continue;
            }
            $cells = [];
            foreach ($duties as $duty) {
                $names = [];
                for ($p = 0; $p < $duty->getSlots(); ++$p) {
                    $name = self::name($slots[$duty->dateForSaturday($saturday)][$duty->getId()][$p] ?? null);
                    if (null !== $name) {
                        $names[] = $name;
                    }
                }
                $cells[] = $names;
            }
            $rows[] = ['saturday' => $saturday, 'date' => Synchronizer::readableDate($saturday, $language), 'cells' => $cells];
        }

        return ['events' => array_values($events), 'duties' => $duties, 'rows' => $rows];
    }

    /** @return list<string> the months (Y-m) of the quarter's Saturdays */
    public static function months(Quarter $quarter): array
    {
        return array_values(array_unique(array_map(static fn (string $s) => substr($s, 0, 7), $quarter->getSaturdays())));
    }

    /** The first name only: a name from the Sheet that germ does not know keeps its first word. */
    private static function name(?Assignment $a): ?string
    {
        if (null === $a || Status::Refused === $a->getStatus()) {
            return null;
        }
        if ($a->isNote()) {
            return $a->getNameInSheet();
        }
        if (null !== $a->getPerson()) {
            return $a->getPerson()->getFirstName();
        }
        $first = preg_split('/\s+/', trim($a->getNameInSheet()))[0] ?? '';

        return '' === $first ? null : mb_convert_case($first, \MB_CASE_TITLE);
    }
}
