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

    public function enCoursPour(\App\Entity\Assignment $place): ?\App\Entity\ReplacementRequest
    {
        return $this->findOneBy(['assignment' => $place, 'state' => \App\Entity\ReplacementRequest::OPEN]);
    }

    /** @return list<\App\Entity\ReplacementRequest> */
    public function echues(\DateTimeImmutable $maintenant): array
    {
        return $this->createQueryBuilder('d')
            ->where('d.state = :etat AND d.deadline <= :maintenant')
            ->setParameter('etat', \App\Entity\ReplacementRequest::OPEN)
            ->setParameter('maintenant', $maintenant)
            ->getQuery()->getResult();
    }
}
