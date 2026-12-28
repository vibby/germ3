<?php

namespace App\Repository;

use App\Entity\Lieu;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Lieu> */
final class LieuRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Lieu::class);
    }

    public function parDefaut(): ?Lieu
    {
        return $this->findOneBy(['parDefaut' => true]) ?? $this->findOneBy([], ['ordre' => 'ASC', 'id' => 'ASC']);
    }

    /** @return list<Lieu> dans l'ordre d'affichage */
    public function enOrdre(): array
    {
        return $this->findBy([], ['ordre' => 'ASC', 'id' => 'ASC']);
    }
}
