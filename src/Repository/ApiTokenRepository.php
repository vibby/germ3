<?php

namespace App\Repository;

use App\Entity\ApiToken;
use App\Entity\Person;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ApiToken> */
class ApiTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, \App\Entity\ApiToken::class);
    }

    public function parJeton(string $jeton): ?\App\Entity\ApiToken
    {
        return $this->findOneBy(['fingerprint' => \App\Entity\ApiToken::fingerprint($jeton)]);
    }

    /** @return list<\App\Entity\ApiToken> les plus récents d'abord */
    public function de(\App\Entity\Person $personne): array
    {
        return $this->findBy(['person' => $personne], ['createdAt' => 'DESC', 'id' => 'DESC']);
    }
}
