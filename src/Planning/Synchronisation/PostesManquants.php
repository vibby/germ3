<?php

namespace App\Planning\Synchronisation;

use App\Entity\Affectation;
use App\Entity\Personne;
use App\Entity\Poste;
use App\Entity\Trimestre;
use App\Repository\AffectationRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Les personnes placées dans le Sheet sur un poste qu'elles n'ont pas. */
final class PostesManquants
{
    public function __construct(
        private readonly AffectationRepository $affectations,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return list<array{personne: Personne, poste: Poste, dates: list<string>}> */
    public function du(Trimestre $trimestre): array
    {
        $manquants = [];
        foreach ($this->places($trimestre) as $a) {
            $cle = $a->getPersonne()->getId().'-'.$a->getPoste()->getId();
            $manquants[$cle] ??= ['personne' => $a->getPersonne(), 'poste' => $a->getPoste(), 'dates' => []];
            $manquants[$cle]['dates'][] = Synchroniseur::dateLisible($a->getDate()->format('Y-m-d'));
        }

        return array_values($manquants);
    }

    public function ajouterLePoste(Personne $personne, Poste $poste): void
    {
        $personne->ajouterPoste($poste);
        $this->em->flush();
    }

    /** La personne reste à ces places sans recevoir le poste ; une nouvelle place sera signalée. */
    public function accepter(Personne $personne, Poste $poste, Trimestre $trimestre): void
    {
        foreach ($this->places($trimestre) as $a) {
            if ($a->getPersonne() === $personne && $a->getPoste() === $poste) {
                $a->accepterSansPoste();
            }
        }
        $this->em->flush();
    }

    /** @return list<Affectation> */
    private function places(Trimestre $trimestre): array
    {
        return array_values(array_filter(
            $this->affectations->findBy(['trimestre' => $trimestre, 'sansPosteAccepte' => false], ['date' => 'ASC']),
            fn (Affectation $a) => null !== $a->getPersonne() && !$a->getPersonne()->aLePoste($a->getPoste()),
        ));
    }
}
