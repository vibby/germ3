<?php

namespace App\Repository;

use App\Entity\Event;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Event> */
final class EventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, \App\Entity\Event::class);
    }

    /** @return list<\App\Entity\Event> dans l'ordre d'affichage */
    public function inOrder(): array
    {
        return $this->findBy([], ['rank' => 'ASC', 'id' => 'ASC']);
    }
}
