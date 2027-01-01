<?php

namespace App\Repository;

use App\Entity\SentMessage;
use App\Entity\Person;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SentMessage> */
class SentMessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, \App\Entity\SentMessage::class);
    }

    /** The message sent by e-mail with this reply token. */
    public function byReplyToken(string $token): ?\App\Entity\SentMessage
    {
        return '' === $token ? null : $this->findOneBy(['replyToken' => hash('sha256', $token)]);
    }

    /** @return list<\DateTimeImmutable> the upcoming Saturdays already reminded to this person */
    public function remindedDays(\App\Entity\Person $person, \DateTimeImmutable $since): array
    {
        $rows = $this->createQueryBuilder('m')
            ->select('DISTINCT m.date AS day')
            ->where('m.person = :personne AND m.date >= :depuis AND m.error IS NULL AND m.request IS NULL AND m.subject IS NULL')
            ->setParameter('personne', $person)
            ->setParameter('depuis', $since, Types::DATE_IMMUTABLE)
            ->getQuery()->getResult();

        return array_column($rows, 'day');
    }
}
