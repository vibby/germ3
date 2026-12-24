<?php

namespace App\Repository;

use App\Entity\Personne;
use App\Planning\Grille\Texte;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Personne> */
class PersonneRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Personne::class);
    }

    /**
     * Une personne au nom presque identique : sans doute une faute de frappe.
     * Compte aussi les personnes créées mais pas encore enregistrées.
     */
    public function laPlusProche(string $nom): ?Personne
    {
        $nouvelles = array_filter(
            $this->getEntityManager()->getUnitOfWork()->getScheduledEntityInsertions(),
            static fn (object $entite) => $entite instanceof Personne,
        );
        $cle = Texte::cle($nom);
        $meilleure = null;
        $ecartMax = max(1, intdiv(\strlen($cle), 4));
        foreach ([...$this->findAll(), ...array_values($nouvelles)] as $personne) {
            foreach ([$personne->getNom(), ...$personne->getAlias()] as $connu) {
                $ecart = levenshtein($cle, Texte::cle($connu));
                if ($ecart <= $ecartMax && !Texte::initialesDifferentes($cle, $connu)) {
                    $meilleure = $personne;
                    $ecartMax = $ecart - 1;
                }
            }
        }

        return $meilleure;
    }
}
