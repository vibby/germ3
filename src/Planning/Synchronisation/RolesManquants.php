<?php

namespace App\Planning\Synchronisation;

use App\Entity\Affectation;
use App\Entity\Personne;
use App\Entity\Role;
use App\Entity\Trimestre;
use App\Repository\AffectationRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Les personnes placées dans le Sheet sur un rôle qu'elles n'ont pas. */
final class RolesManquants
{
    public function __construct(
        private readonly AffectationRepository $affectations,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return list<array{personne: Personne, role: Role, dates: list<string>}> */
    public function du(Trimestre $trimestre): array
    {
        $manquants = [];
        foreach ($this->places($trimestre) as $a) {
            $cle = $a->getPersonne()->getId().'-'.$a->getRole()->getId();
            $manquants[$cle] ??= ['personne' => $a->getPersonne(), 'role' => $a->getRole(), 'dates' => []];
            $manquants[$cle]['dates'][] = Synchroniseur::dateLisible($a->getDate()->format('Y-m-d'));
        }

        return array_values($manquants);
    }

    public function ajouterLeRole(Personne $personne, Role $role): void
    {
        $personne->ajouterRole($role);
        $this->em->flush();
    }

    /** La personne reste à ces places sans recevoir le rôle ; une nouvelle place sera signalée. */
    public function accepter(Personne $personne, Role $role, Trimestre $trimestre): void
    {
        foreach ($this->places($trimestre) as $a) {
            if ($a->getPersonne() === $personne && $a->getRole() === $role) {
                $a->accepterSansRole();
            }
        }
        $this->em->flush();
    }

    /** @return list<Affectation> */
    private function places(Trimestre $trimestre): array
    {
        return array_values(array_filter(
            $this->affectations->findBy(['trimestre' => $trimestre, 'sansRoleAccepte' => false], ['date' => 'ASC']),
            fn (Affectation $a) => null !== $a->getPersonne() && !$a->getPersonne()->aLeRole($a->getRole()),
        ));
    }
}
