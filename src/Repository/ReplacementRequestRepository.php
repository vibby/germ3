<?php

namespace App\Repository;

use App\Entity\Assignment;
use App\Entity\ReplacementRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ReplacementRequest> */
final class ReplacementRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, \App\Entity\ReplacementRequest::class);
    }

    public function pendingFor(\App\Entity\Assignment $slot): ?\App\Entity\ReplacementRequest
    {
        return $this->findOneBy(['assignment' => $slot, 'state' => \App\Entity\ReplacementRequest::OPEN]);
    }

    /** @return list<\App\Entity\ReplacementRequest> */
    public function overdue(\DateTimeImmutable $now): array
    {
        return $this->createQueryBuilder('d')
            ->where('d.state = :state AND d.deadline <= :now')
            ->setParameter('state', \App\Entity\ReplacementRequest::OPEN)
            ->setParameter('now', $now)
            ->getQuery()->getResult();
    }
}
