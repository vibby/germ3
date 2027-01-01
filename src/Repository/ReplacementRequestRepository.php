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
        parent::__construct($registry, ReplacementRequest::class);
    }

    public function pendingFor(Assignment $slot): ?ReplacementRequest
    {
        return $this->findOneBy(['assignment' => $slot, 'state' => ReplacementRequest::OPEN]);
    }

    /** @return list<ReplacementRequest> */
    public function overdue(\DateTimeImmutable $now): array
    {
        return $this->createQueryBuilder('d')
            ->where('d.state = :state AND d.deadline <= :now')
            ->setParameter('state', ReplacementRequest::OPEN)
            ->setParameter('now', $now)
            ->getQuery()->getResult();
    }
}
