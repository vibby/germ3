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
 * J-15 : remplit les places libres du trimestre avec les disponibilités
 * données (sans réponse, une personne est disponible) et l'écrit dans le
 * Google Sheet. Les cases déjà remplies à la main ne changent pas.
 */
final class AutoFill implements CycleStep
{
    public function __construct(
        private readonly QuarterGenerator $generator,
        private readonly Proposal $proposal,
        private readonly Synchronizer $synchronizer,
        private readonly \App\Repository\DutyRepository $duties,
        private readonly EntityManagerInterface $em,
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
        // Les dernières saisies à la main dans le Sheet comptent.
        $this->synchronizer->pull($quarter);

        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        $toWrite = $empty = [];
        $names = [];
        foreach ($this->duties->inOrder() as $duty) {
            $names[$duty->getId()] = $duty->getLabel();
        }
        foreach ($this->proposal->propose($quarter, $today) as $date => $byDuty) {
            foreach ($byDuty as $dutyId => $people) {
                foreach ($people as $person) {
                    if (null === $person) {
                        $empty[] = sprintf('%s (%s)', Synchronizer::readableDate($date), mb_strtolower($names[$dutyId]));
                    } else {
                        $toWrite[$date][$dutyId][] = $person;
                    }
                }
            }
        }
        $result = [] === $toWrite ? ['ecrites' => 0, 'ignorees' => 0] : $this->synchronizer->fill($quarter, $toWrite);

        $summary = sprintf('%d place(s) remplie(s) %s.', $result['ecrites'], $quarter->isLinked() ? 'dans le Google Sheet' : 'dans le planning');
        if ($result['ignorees'] > 0) {
            $summary .= sprintf(' %d laissée(s) de côté (case remplie entre-temps ou introuvable).', $result['ignorees']);
        }
        if ([] !== $empty) {
            $summary .= sprintf(' %d place(s) sans personne disponible : %s.', \count($empty), implode(', ', $empty));
            $this->em->persist(new \App\Entity\Alert($quarter, 'Remplissage automatique : personne n’est disponible pour '.implode(', ', $empty).'.'));
            $this->em->flush();
        }

        return $summary;
    }
}
