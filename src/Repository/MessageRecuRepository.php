<?php

namespace App\Repository;

use App\Entity\MessageRecu;
use App\Entity\Personne;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<MessageRecu> */
class MessageRecuRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MessageRecu::class);
    }

    public function derniereReponse(Personne $personne, \DateTimeImmutable $jour): ?MessageRecu
    {
        return $this->findOneBy(['personne' => $personne, 'jour' => $jour], ['envoyeLe' => 'DESC', 'id' => 'DESC']);
    }
}
