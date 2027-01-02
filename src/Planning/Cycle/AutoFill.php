<?php

namespace App\Planning\Cycle;

use App\Planning\Filling\Proposal;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Planning\Sync\Synchronizer;
use App\Repository\DutyRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * D-15: fills the quarter's free slots with the availability given (without
 * an answer, a person is available) and writes it into the Google Sheet.
 * Cells already filled by hand do not change.
 */
final class AutoFill implements CycleStep
{
    public function __construct(
        private readonly QuarterGenerator $generator,
        private readonly Proposal $proposal,
        private readonly Synchronizer $synchronizer,
        private readonly DutyRepository $duties,
        private readonly EntityManagerInterface $em,
        private readonly \App\Planning\Alerts $alerts,
        private readonly ClockInterface $clock,
        private readonly \App\Planning\History\ChangeContext $history,
    ) {
    }

    public function code(): string
    {
        return 'planning';
    }

    public function run(QuarterPeriod $period): Summary
    {
        $quarter = $this->generator->quarterOf($period)
            ?? throw new \App\Language\Failure('No Google Sheet is linked to this quarter.');
        // The last entries made by hand in the Sheet count.
        $this->synchronizer->pull($quarter);

        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        $toWrite = $emptyAlert = [];
        $names = [];
        foreach ($this->duties->inOrder() as $duty) {
            $names[$duty->getId()] = $duty->getLabel();
        }
        foreach ($this->proposal->propose($quarter, $today) as $date => $byDuty) {
            foreach ($byDuty as $dutyId => $people) {
                foreach ($people as $person) {
                    if (null === $person) {
                        $emptyAlert[] = \App\Planning\Alerts::trans('%date% (%duty%)', ['%date%' => \App\Planning\Alerts::day($date), '%duty%' => mb_strtolower($names[$dutyId])]);
                    } else {
                        $toWrite[$date][$dutyId][] = $person;
                    }
                }
            }
        }
        $result = [] === $toWrite ? ['written' => 0, 'skipped' => 0] : $this->history->during(\App\Planning\History\Channel::Automatic, null, fn () => $this->synchronizer->fill($quarter, $toWrite));

        $summary = (new Summary())->with($quarter->isLinked() ? '%count% place(s) filled in the Google Sheet.' : '%count% place(s) filled in the schedule.', ['%count%' => (string) $result['written']]);
        if ($result['skipped'] > 0) {
            $summary = $summary->with('%count% left aside (cell filled in the meantime or not found).', ['%count%' => (string) $result['skipped']]);
        }
        if ([] !== $emptyAlert) {
            $summary = $summary->with('%count% place(s) with nobody available: %slots%.', ['%count%' => (string) \count($emptyAlert), '%slots%' => \App\Planning\Alerts::list($emptyAlert, ',')]);
            $this->alerts->add($quarter, 'Automatic filling: nobody is available for %slots%.', ['%slots%' => \App\Planning\Alerts::list($emptyAlert, ',')]);
            $this->em->flush();
        }

        return $summary;
    }
}
