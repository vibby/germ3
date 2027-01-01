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
        parent::__construct($registry, Department::class);
    }

    /** @return list<Department> in alphabetical order */
    public function inOrder(): array
    {
        return $this->findBy([], ['name' => 'ASC']);
    }

    /** The department with this name, ignoring accents and case. */
    public function named(string $name, ?Department $except = null): ?Department
    {
        foreach ($this->findAll() as $department) {
            if ($department !== $except && Text::label($department->getName()) === Text::label($name)) {
                return $department;
            }
        }

        return null;
    }
}
