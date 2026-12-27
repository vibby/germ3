<?php

namespace App\Repository;

use App\Entity\Affectation;
use App\Entity\DemandeRemplacement;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<DemandeRemplacement> */
final class DemandeRemplacementRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DemandeRemplacement::class);
    }

    public function enCoursPour(Affectation $place): ?DemandeRemplacement
    {
        return $this->findOneBy(['place' => $place, 'etat' => DemandeRemplacement::EN_COURS]);
    }

    /** @return list<DemandeRemplacement> */
    public function echues(\DateTimeImmutable $maintenant): array
    {
        return $this->createQueryBuilder('d')
            ->where('d.etat = :etat AND d.echeance <= :maintenant')
            ->setParameter('etat', DemandeRemplacement::EN_COURS)
            ->setParameter('maintenant', $maintenant)
            ->getQuery()->getResult();
    }
}
