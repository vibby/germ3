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
        $user = $this->security->getUser();
        $id = $user instanceof AdminUser ? $user->getDepartment() : null;
        $department = null === $id ? null : $this->em->find(\App\Entity\Department::class, $id);
        if (null === $department) {
            // Ni super admin, ni département connu : rien.
            throw new \LogicException('Responsable sans périmètre.');
        }

        return $department;
    }

    public function covers(\App\Entity\Duty $duty): bool
    {
        return $this->isSuperAdmin() || (null !== $duty->getDepartment() && $duty->getDepartment()->getId() === $this->department()->getId());
    }

    /**
     * @param list<\App\Entity\Duty> $duties
     *
     * @return list<\App\Entity\Duty> ceux que le responsable remplit, dans le même ordre
     */
    public function duties(array $duties): array
    {
        return $this->isSuperAdmin() ? $duties : array_values(array_filter($duties, $this->covers(...)));
    }

    /**
     * Un super admin voit toutes les alertes ; un responsable de département,
     * celles des postes de son département.
     *
     * @param list<\App\Entity\Alert> $alerts
     *
     * @return list<\App\Entity\Alert>
     */
    public function alerts(array $alerts): array
    {
        return $this->isSuperAdmin() ? $alerts : array_values(array_filter($alerts, fn (\App\Entity\Alert $a) => null !== $a->getDuty() && $this->covers($a->getDuty())));
    }
}
