<?php

namespace App\Security;

use App\Entity\Alert;
use App\Entity\Department;
use App\Entity\Duty;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * What the logged-in coordinator can fill: every position for a super admin,
 * or only those of their department.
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

    /** null for a super admin. */
    public function department(): ?\App\Entity\Department
    {
        if ($this->isSuperAdmin()) {
            return null;
        }
        $user = $this->security->getUser();
        $id = $user instanceof AdminUser ? $user->getDepartment() : null;
        $department = null === $id ? null : $this->em->find(\App\Entity\Department::class, $id);
        if (null === $department) {
            // Neither super admin, nor a known department: nothing.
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
     * @return list<\App\Entity\Duty> those the coordinator fills, in the same order
     */
    public function duties(array $duties): array
    {
        return $this->isSuperAdmin() ? $duties : array_values(array_filter($duties, $this->covers(...)));
    }

    /**
     * A super admin sees every alert; a department coordinator, those of the
     * positions of their department.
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
