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
final class Scope
{
    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function isSuperAdmin(): bool
    {
        return $this->security->isGranted('ROLE_SUPER_ADMIN');
    }

    /** null pour un super admin. */
    public function department(): ?\App\Entity\Department
    {
        if ($this->isSuperAdmin()) {
            return null;
        }
        $utilisateur = $this->security->getUser();
        $id = $utilisateur instanceof AdminUser ? $utilisateur->getDepartment() : null;
        $departement = null === $id ? null : $this->em->find(\App\Entity\Department::class, $id);
        if (null === $departement) {
            // Ni super admin, ni département connu : rien.
            throw new \LogicException('Responsable sans périmètre.');
        }

        return $departement;
    }

    public function covers(\App\Entity\Duty $poste): bool
    {
        return $this->isSuperAdmin() || (null !== $poste->getDepartment() && $poste->getDepartment()->getId() === $this->department()->getId());
    }

    /**
     * @param list<\App\Entity\Duty> $postes
     *
     * @return list<\App\Entity\Duty> ceux que le responsable remplit, dans le même ordre
     */
    public function duties(array $postes): array
    {
        return $this->isSuperAdmin() ? $postes : array_values(array_filter($postes, $this->covers(...)));
    }

    /**
     * Un super admin voit toutes les alertes ; un responsable de département,
     * celles des postes de son département.
     *
     * @param list<\App\Entity\Alert> $alertes
     *
     * @return list<\App\Entity\Alert>
     */
    public function alerts(array $alertes): array
    {
        return $this->isSuperAdmin() ? $alertes : array_values(array_filter($alertes, fn (\App\Entity\Alert $a) => null !== $a->getDuty() && $this->covers($a->getDuty())));
    }
}
