<?php

namespace App\Security;

use App\Entity\Alerte;
use App\Entity\Departement;
use App\Entity\Poste;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Ce que le responsable connecté peut remplir : tous les postes pour un super
 * admin, ou seulement ceux de son département.
 */
final class Perimetre
{
    public function __construct(
        private readonly Security $securite,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function estSuperAdmin(): bool
    {
        return $this->securite->isGranted('ROLE_SUPER_ADMIN');
    }

    /** null pour un super admin. */
    public function departement(): ?Departement
    {
        if ($this->estSuperAdmin()) {
            return null;
        }
        $utilisateur = $this->securite->getUser();
        $id = $utilisateur instanceof Responsable ? $utilisateur->getDepartement() : null;
        $departement = null === $id ? null : $this->em->find(Departement::class, $id);
        if (null === $departement) {
            // Ni super admin, ni département connu : rien.
            throw new \LogicException('Responsable sans périmètre.');
        }

        return $departement;
    }

    public function couvre(Poste $poste): bool
    {
        return $this->estSuperAdmin() || (null !== $poste->getDepartement() && $poste->getDepartement()->getId() === $this->departement()->getId());
    }

    /**
     * @param list<Poste> $postes
     *
     * @return list<Poste> ceux que le responsable remplit, dans le même ordre
     */
    public function postes(array $postes): array
    {
        return $this->estSuperAdmin() ? $postes : array_values(array_filter($postes, $this->couvre(...)));
    }

    /**
     * Un super admin voit toutes les alertes ; un responsable de département,
     * celles des postes de son département.
     *
     * @param list<Alerte> $alertes
     *
     * @return list<Alerte>
     */
    public function alertes(array $alertes): array
    {
        return $this->estSuperAdmin() ? $alertes : array_values(array_filter($alertes, fn (Alerte $a) => null !== $a->getPoste() && $this->couvre($a->getPoste())));
    }
}
