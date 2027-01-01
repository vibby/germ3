<?php

namespace App\Planning\Cycle;

use App\Entity\Alert;
use App\Planning\Filling\Proposal;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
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
        private readonly \App\Repository\DutyRepository $duties,
        private readonly EntityManagerInterface $em,
        private readonly \App\Planning\Alerts $alerts,
        private readonly ClockInterface $clock,
    ) {
    }

    public function code(): string
    {
        return 'planning';
    }

    public function run(QuarterPeriod $period): string
    {
        $quarter = $this->generator->quarterOf($period)
            ?? throw new \RuntimeException('aucun Google Sheet n’est relié à ce trimestre.');
        // The last entries made by hand in the Sheet count.
        $this->synchronizer->pull($quarter);

        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        $toWrite = $empty = $emptyAlert = [];
        $names = [];
        foreach ($this->duties->inOrder() as $duty) {
            $names[$duty->getId()] = $duty->getLabel();
        }
        foreach ($this->proposal->propose($quarter, $today) as $date => $byDuty) {
            foreach ($byDuty as $dutyId => $people) {
                foreach ($people as $person) {
                    if (null === $person) {
                        $empty[] = sprintf('%s (%s)', Synchronizer::readableDate($date), mb_strtolower($names[$dutyId]));
                        $emptyAlert[] = \App\Planning\Alerts::trans('%date% (%duty%)', ['%date%' => \App\Planning\Alerts::day($date), '%duty%' => mb_strtolower($names[$dutyId])]);
                    } else {
                        $toWrite[$date][$dutyId][] = $person;
                    }
                }
            }
        }
        $result = [] === $toWrite ? ['written' => 0, 'skipped' => 0] : $this->synchronizer->fill($quarter, $toWrite);

        $summary = sprintf('%d place(s) remplie(s) %s.', $result['written'], $quarter->isLinked() ? 'dans le Google Sheet' : 'dans le planning');
        if ($result['skipped'] > 0) {
            $summary .= sprintf(' %d laissée(s) de côté (case remplie entre-temps ou introuvable).', $result['skipped']);
        }
        if ([] !== $empty) {
            $summary .= sprintf(' %d place(s) sans personne disponible : %s.', \count($empty), implode(', ', $empty));
            $this->alerts->add($quarter, 'Automatic filling: nobody is available for %slots%.', ['%slots%' => \App\Planning\Alerts::list($emptyAlert, ',')]);
            $this->em->flush();
        }

        return $summary;
    }
}
