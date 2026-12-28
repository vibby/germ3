<?php

namespace App\Repository;

use App\Entity\Poste;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Poste> */
class PosteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Poste::class);
    }

    /** @return list<Poste> dans l'ordre d'affichage */
    public function enOrdre(): array
    {
        // Par événement, puis dans l'ordre de l'événement.
        return $this->createQueryBuilder('p')->join('p.evenement', 'e')->addSelect('e')
            ->orderBy('e.ordre')->addOrderBy('e.id')->addOrderBy('p.ordre')->addOrderBy('p.id')
            ->getQuery()->getResult();
    }
}
