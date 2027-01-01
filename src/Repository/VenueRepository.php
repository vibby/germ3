<?php

namespace App\Repository;

use App\Entity\Venue;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Venue> */
final class VenueRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Venue::class);
    }

    public function byDefault(): ?Venue
    {
        return $this->findOneBy(['isDefault' => true]) ?? $this->findOneBy([], ['rank' => 'ASC', 'id' => 'ASC']);
    }

    /** @return list<Venue> in display order */
    public function inOrder(): array
    {
        return $this->findBy([], ['rank' => 'ASC', 'id' => 'ASC']);
    }
}
