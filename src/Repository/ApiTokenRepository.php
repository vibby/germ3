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
        parent::__construct($registry, ApiToken::class);
    }

    public function byToken(string $token): ?ApiToken
    {
        return $this->findOneBy(['fingerprint' => ApiToken::fingerprint($token)]);
    }

    /** @return list<ApiToken> most recent first */
    public function de(Person $person): array
    {
        return $this->findBy(['person' => $person], ['createdAt' => 'DESC', 'id' => 'DESC']);
    }
}
