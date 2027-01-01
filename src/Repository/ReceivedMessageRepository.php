<?php

namespace App\Repository;

use App\Entity\Person;
use App\Entity\ReceivedMessage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ReceivedMessage> */
class ReceivedMessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ReceivedMessage::class);
    }

    public function lastReply(Person $person, \DateTimeImmutable $day): ?ReceivedMessage
    {
        return $this->findOneBy(['person' => $person, 'day' => $day], ['sentAt' => 'DESC', 'id' => 'DESC']);
    }
}
