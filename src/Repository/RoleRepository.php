<?php

namespace App\Repository;

use App\Entity\Role;
use App\Planning\Grille\Texte;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Role> */
class RoleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Role::class);
    }

    /** @return list<Role> par ordre alphabétique */
    public function enOrdre(): array
    {
        return $this->findBy([], ['libelle' => 'ASC']);
    }

    /** Le rôle de ce nom, sans tenir compte des accents ni des majuscules. */
    public function nomme(string $libelle): ?Role
    {
        foreach ($this->findAll() as $role) {
            if (Texte::libelle($role->getLibelle()) === Texte::libelle($libelle)) {
                return $role;
            }
        }

        return null;
    }
}
