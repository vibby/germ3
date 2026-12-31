<?php

namespace App\Security;

use App\Entity\Alert;
use App\Entity\Department;
use App\Entity\Duty;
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
    public function departement(): ?\App\Entity\Department
    {
        if ($this->estSuperAdmin()) {
            return null;
        }
        $utilisateur = $this->securite->getUser();
        $id = $utilisateur instanceof Responsable ? $utilisateur->getDepartement() : null;
        $departement = null === $id ? null : $this->em->find(\App\Entity\Department::class, $id);
        if (null === $departement) {
            // Ni super admin, ni département connu : rien.
            throw new \LogicException('Responsable sans périmètre.');
        }

        return $departement;
    }

    public function couvre(\App\Entity\Duty $poste): bool
    {
        return $this->estSuperAdmin() || (null !== $poste->getDepartment() && $poste->getDepartment()->getId() === $this->departement()->getId());
    }

    /**
     * @param list<\App\Entity\Duty> $postes
     *
     * @return list<\App\Entity\Duty> ceux que le responsable remplit, dans le même ordre
     */
    public function postes(array $postes): array
    {
        return $this->estSuperAdmin() ? $postes : array_values(array_filter($postes, $this->couvre(...)));
    }

    /**
     * Un super admin voit toutes les alertes ; un responsable de département,
     * celles des postes de son département.
     *
     * @param list<\App\Entity\Alert> $alertes
     *
     * @return list<\App\Entity\Alert>
     */
    public function alertes(array $alertes): array
    {
        return $this->estSuperAdmin() ? $alertes : array_values(array_filter($alertes, fn (\App\Entity\Alert $a) => null !== $a->getDuty() && $this->couvre($a->getDuty())));
    }
}
