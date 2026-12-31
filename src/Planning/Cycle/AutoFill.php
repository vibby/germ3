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
        private readonly Proposal $proposition,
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

    public function run(QuarterPeriod $periode): string
    {
        $trimestre = $this->generator->quarterOf($periode)
            ?? throw new \RuntimeException('aucun Google Sheet n’est relié à ce trimestre.');
        // Les dernières saisies à la main dans le Sheet comptent.
        $this->synchronizer->pull($trimestre);

        $aujourdhui = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        $aEcrire = $vides = [];
        $noms = [];
        foreach ($this->duties->enOrdre() as $poste) {
            $noms[$poste->getId()] = $poste->getLabel();
        }
        foreach ($this->proposition->propose($trimestre, $aujourdhui) as $date => $parPoste) {
            foreach ($parPoste as $idPoste => $personnes) {
                foreach ($personnes as $personne) {
                    if (null === $personne) {
                        $vides[] = sprintf('%s (%s)', Synchronizer::readableDate($date), mb_strtolower($noms[$idPoste]));
                    } else {
                        $aEcrire[$date][$idPoste][] = $personne;
                    }
                }
            }
        }
        $resultat = [] === $aEcrire ? ['ecrites' => 0, 'ignorees' => 0] : $this->synchronizer->fill($trimestre, $aEcrire);

        $resume = sprintf('%d place(s) remplie(s) %s.', $resultat['ecrites'], $trimestre->isLinked() ? 'dans le Google Sheet' : 'dans le planning');
        if ($resultat['ignorees'] > 0) {
            $resume .= sprintf(' %d laissée(s) de côté (case remplie entre-temps ou introuvable).', $resultat['ignorees']);
        }
        if ([] !== $vides) {
            $resume .= sprintf(' %d place(s) sans personne disponible : %s.', \count($vides), implode(', ', $vides));
            $this->em->persist(new \App\Entity\Alert($trimestre, 'Remplissage automatique : personne n’est disponible pour '.implode(', ', $vides).'.'));
            $this->em->flush();
        }

        return $resume;
    }
}
