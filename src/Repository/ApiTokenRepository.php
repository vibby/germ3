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

    public function byToken(string $token): ?\App\Entity\ApiToken
    {
        return $this->findOneBy(['fingerprint' => \App\Entity\ApiToken::fingerprint($token)]);
    }

    /** @return list<\App\Entity\ApiToken> les plus récents d'abord */
    public function de(\App\Entity\Person $person): array
    {
        return $this->findBy(['person' => $person], ['createdAt' => 'DESC', 'id' => 'DESC']);
    }
}
