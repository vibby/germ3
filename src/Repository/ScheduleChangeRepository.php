<?php

namespace App\Repository;

use App\Entity\Quarter;
use App\Entity\ScheduleChange;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ScheduleChange> */
final class ScheduleChangeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ScheduleChange::class);
    }

    /**
     * The latest changes first, of a quarter or all of them, and only those
     * where a name appears (before, after or as the one who made the change).
     *
     * @return list<ScheduleChange>
     */
    public function latest(?Quarter $quarter = null, string $name = '', int $limit = 200): array
    {
        $query = $this->createQueryBuilder('c')->orderBy('c.at', 'DESC')->addOrderBy('c.id', 'DESC')->setMaxResults($limit);
        if (null !== $quarter) {
            $query->andWhere('c.quarter = :quarter')->setParameter('quarter', $quarter);
        }
        if ('' !== $name) {
            $query->andWhere('c.before LIKE :name OR c.after LIKE :name OR c.actor LIKE :name')->setParameter('name', '%'.addcslashes($name, '%_\\').'%');
        }
        /** @var list<ScheduleChange> $changes */
        $changes = $query->getQuery()->getResult();

        return $changes;
    }
}
