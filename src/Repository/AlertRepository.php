<?php

namespace App\Repository;

use App\Entity\Alert;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Alert> */
class AlertRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, \App\Entity\Alert::class);
    }

    /**
     * Alerts not handled yet: the quarter's, and those of no quarter (Meta's answers on the templates).
     *
     * @return list<Alert>
     */
    public function toHandle(\App\Entity\Quarter $quarter): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.handledAt IS NULL')
            ->andWhere('a.quarter = :quarter OR a.quarter IS NULL')
            ->setParameter('quarter', $quarter)
            ->orderBy('a.id', 'DESC')
            ->getQuery()->getResult();
    }
}
