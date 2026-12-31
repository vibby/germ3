<?php

namespace App\Repository;

use App\Entity\Department;
use App\Planning\Grid\Text;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Department> */
class DepartmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, \App\Entity\Department::class);
    }

    /** @return list<\App\Entity\Department> par ordre alphabétique */
    public function enOrdre(): array
    {
        return $this->findBy([], ['name' => 'ASC']);
    }

    /** Le département de ce nom, sans tenir compte des accents ni des majuscules. */
    public function nomme(string $nom, ?\App\Entity\Department $sauf = null): ?\App\Entity\Department
    {
        foreach ($this->findAll() as $departement) {
            if ($departement !== $sauf && Text::label($departement->getName()) === Text::label($nom)) {
                return $departement;
            }
        }

        return null;
    }
}
