<?php

namespace App\Planning\Cycle;

use App\Entity\Alert;
use App\Planning\Remplissage\Proposition;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Repository\DutyRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * J-15 : remplit les places libres du trimestre avec les disponibilités
 * données (sans réponse, une personne est disponible) et l'écrit dans le
 * Google Sheet. Les cases déjà remplies à la main ne changent pas.
 */
final class RemplissageAutomatique implements EtapeDuCycle
{
    public function __construct(
        private readonly GenerateurTrimestre $generateur,
        private readonly Proposition $proposition,
        private readonly Synchroniseur $synchroniseur,
        private readonly \App\Repository\DutyRepository $postes,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
    ) {
    }

    public function code(): string
    {
        return 'planning';
    }

    public function executer(PeriodeTrimestre $periode): string
    {
        $trimestre = $this->generateur->trimestreDe($periode)
            ?? throw new \RuntimeException('aucun Google Sheet n’est relié à ce trimestre.');
        // Les dernières saisies à la main dans le Sheet comptent.
        $this->synchroniseur->tirer($trimestre);

        $aujourdhui = $this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        $aEcrire = $vides = [];
        $noms = [];
        foreach ($this->postes->enOrdre() as $poste) {
            $noms[$poste->getId()] = $poste->getLabel();
        }
        foreach ($this->proposition->proposer($trimestre, $aujourdhui) as $date => $parPoste) {
            foreach ($parPoste as $idPoste => $personnes) {
                foreach ($personnes as $personne) {
                    if (null === $personne) {
                        $vides[] = sprintf('%s (%s)', Synchroniseur::dateLisible($date), mb_strtolower($noms[$idPoste]));
                    } else {
                        $aEcrire[$date][$idPoste][] = $personne;
                    }
                }
            }
        }
        $resultat = [] === $aEcrire ? ['ecrites' => 0, 'ignorees' => 0] : $this->synchroniseur->remplir($trimestre, $aEcrire);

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
