<?php

namespace App\Repository;

use App\Entity\AvailabilityLink;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<AvailabilityLink> */
final class AvailabilityLinkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, \App\Entity\AvailabilityLink::class);
    }
}
