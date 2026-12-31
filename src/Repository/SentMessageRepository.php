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

    /** Le message envoyé par e-mail avec ce jeton de réponse. */
    public function parJetonDeReponse(string $jeton): ?\App\Entity\SentMessage
    {
        return '' === $jeton ? null : $this->findOneBy(['replyToken' => hash('sha256', $jeton)]);
    }

    /** @return list<\DateTimeImmutable> les samedis à venir déjà rappelés à cette personne */
    public function joursRappeles(\App\Entity\Person $personne, \DateTimeImmutable $depuis): array
    {
        $lignes = $this->createQueryBuilder('m')
            ->select('DISTINCT m.date AS jour')
            ->where('m.person = :personne AND m.date >= :depuis AND m.error IS NULL AND m.request IS NULL AND m.subject IS NULL')
            ->setParameter('personne', $personne)
            ->setParameter('depuis', $depuis, Types::DATE_IMMUTABLE)
            ->getQuery()->getResult();

        return array_column($lignes, 'jour');
    }
}
