<?php

namespace App\Repository;

use App\Entity\Departement;
use App\Planning\Grille\Texte;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Departement> */
class DepartementRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Departement::class);
    }

    /** @return list<Departement> par ordre alphabétique */
    public function enOrdre(): array
    {
        return $this->findBy([], ['nom' => 'ASC']);
    }

    /** Le département de ce nom, sans tenir compte des accents ni des majuscules. */
    public function nomme(string $nom, ?Departement $sauf = null): ?Departement
    {
        foreach ($this->findAll() as $departement) {
            if ($departement !== $sauf && Texte::libelle($departement->getNom()) === Texte::libelle($nom)) {
                return $departement;
            }
        }

        return null;
    }
}
