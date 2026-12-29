<?php

namespace App\Repository;

use App\Entity\MessageWhatsapp;
use App\Entity\Personne;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<MessageWhatsapp> */
class MessageWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MessageWhatsapp::class);
    }

    /** Le message envoyé par e-mail avec ce jeton de réponse. */
    public function parJetonDeReponse(string $jeton): ?MessageWhatsapp
    {
        return '' === $jeton ? null : $this->findOneBy(['jetonReponse' => hash('sha256', $jeton)]);
    }

    /** @return list<\DateTimeImmutable> les samedis à venir déjà rappelés à cette personne */
    public function joursRappeles(Personne $personne, \DateTimeImmutable $depuis): array
    {
        $lignes = $this->createQueryBuilder('m')
            ->select('DISTINCT m.date AS jour')
            ->where('m.personne = :personne AND m.date >= :depuis AND m.erreur IS NULL AND m.demande IS NULL AND m.sujet IS NULL')
            ->setParameter('personne', $personne)
            ->setParameter('depuis', $depuis, Types::DATE_IMMUTABLE)
            ->getQuery()->getResult();

        return array_column($lignes, 'jour');
    }
}
