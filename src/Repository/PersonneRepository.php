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
     * Une page de la liste des personnes, par ordre alphabétique : le nom (ou
     * une autre orthographe) contient le texte cherché, sans tenir compte des
     * majuscules ni des accents ; la personne a le rôle choisi.
     *
     * @return array{personnes: list<Personne>, total: int}
     */
    public function rechercher(string $nom, ?int $idRole, int $page, int $parPage): array
    {
        $requete = $this->createQueryBuilder('p')->orderBy('p.nom', 'ASC');
        $nom = trim($nom);
        if ('' !== $nom) {
            $motif = '%'.addcslashes($nom, '%_\\').'%';
            // Les autres orthographes sont du JSON, comparé tel quel : en majuscules, comme le Sheet.
            $requete->andWhere('p.nom LIKE :nom OR p.alias LIKE :alias')->setParameter('nom', $motif)->setParameter('alias', mb_strtoupper($motif));
        }
        if (null !== $idRole) {
            $requete->andWhere(':role MEMBER OF p.roles')->setParameter('role', $idRole);
        }
        $requete->setFirstResult(($page - 1) * $parPage)->setMaxResults($parPage);
        $pages = new \Doctrine\ORM\Tools\Pagination\Paginator($requete, fetchJoinCollection: false);

        return ['personnes' => iterator_to_array($pages, false), 'total' => \count($pages)];
    }

    /** Pourquoi ce nom ne peut pas être donné à cette personne (null : une nouvelle). */
    public function refusDuNom(string $nom, ?Personne $personne = null): ?string
    {
        if ('' === Texte::nom($nom)) {
            return 'Indiquez un nom.';
        }
        if (mb_strlen($nom) > 100) {
            return 'Un nom ne peut pas dépasser 100 caractères.';
        }
        if (!Texte::estUnePersonne($nom)) {
            return sprintf('« %s » n’est pas un nom de personne dans le planning.', $nom);
        }
        foreach ($this->findAll() as $autre) {
            if ($autre !== $personne && $autre->repondA($nom)) {
                return sprintf('« %s » désigne déjà %s. Deux personnes ne peuvent pas avoir le même nom : ajoutez une initiale.', $nom, $autre->getNom());
            }
        }

        return null;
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
