<?php

namespace App\Repository;

use App\Entity\ReceivedMessage;
use App\Entity\Person;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ReceivedMessage> */
class ReceivedMessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, \App\Entity\ReceivedMessage::class);
    }

    public function lastReply(\App\Entity\Person $person, \DateTimeImmutable $day): ?\App\Entity\ReceivedMessage
    {
        return $this->findOneBy(['person' => $person, 'day' => $day], ['sentAt' => 'DESC', 'id' => 'DESC']);
    }
}
