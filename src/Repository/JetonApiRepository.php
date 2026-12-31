<?php

namespace App\Repository;

use App\Entity\JetonApi;
use App\Entity\Personne;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<JetonApi> */
class JetonApiRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, JetonApi::class);
    }

    public function parJeton(string $jeton): ?JetonApi
    {
        return $this->findOneBy(['empreinte' => JetonApi::empreinte($jeton)]);
    }

    /** @return list<JetonApi> les plus récents d'abord */
    public function de(Personne $personne): array
    {
        return $this->findBy(['personne' => $personne], ['creeLe' => 'DESC', 'id' => 'DESC']);
    }
}
