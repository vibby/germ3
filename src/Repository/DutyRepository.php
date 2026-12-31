<?php

namespace App\Repository;

use App\Entity\Duty;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Duty> */
class DutyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, \App\Entity\Duty::class);
    }

    /** @return list<\App\Entity\Duty> dans l'ordre d'affichage */
    public function enOrdre(): array
    {
        // Par événement, puis dans l'ordre de l'événement.
        return $this->createQueryBuilder('p')->join('p.event', 'e')->addSelect('e')
            ->orderBy('e.rank')->addOrderBy('e.id')->addOrderBy('p.rank')->addOrderBy('p.id')
            ->getQuery()->getResult();
    }
}
