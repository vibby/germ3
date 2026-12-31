<?php

namespace App\Repository;

use App\Entity\Person;
use App\Planning\Grille\Texte;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Translation\TranslatableMessage;

use function Symfony\Component\Translation\t;

/** @extends ServiceEntityRepository<Person> */
class PersonRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, \App\Entity\Person::class);
    }

    /**
     * Une page de la liste des personnes, par ordre alphabétique : le nom (ou
     * une autre orthographe) contient le texte cherché, sans tenir compte des
     * majuscules ni des accents ; la personne a le rôle choisi.
     *
     * @return array{personnes: list<\App\Entity\Person>, total: int}
     */
    public function rechercher(string $nom, ?int $idRole, int $page, int $parPage): array
    {
        $requete = $this->filtre($nom, $idRole);
        $requete->setFirstResult(($page - 1) * $parPage)->setMaxResults($parPage);
        $pages = new \Doctrine\ORM\Tools\Pagination\Paginator($requete, fetchJoinCollection: false);

        return ['personnes' => iterator_to_array($pages, false), 'total' => \count($pages)];
    }

    /** Toutes les personnes de ce filtre, sans pages (pour la carte). @return list<Person> */
    public function filtrer(string $nom, ?int $idRole): array
    {
        return $this->filtre($nom, $idRole)->getQuery()->getResult();
    }

    private function filtre(string $nom, ?int $idRole): \Doctrine\ORM\QueryBuilder
    {
        $requete = $this->createQueryBuilder('p')->orderBy('p.name', 'ASC');
        $nom = trim($nom);
        if ('' !== $nom) {
            $motif = '%'.addcslashes($nom, '%_\\').'%';
            // Les autres orthographes sont du JSON, comparé tel quel : en majuscules, comme le Sheet.
            $requete->andWhere("p.name LIKE :nom OR p.alias LIKE :alias OR p.firstName LIKE :nom OR p.lastName LIKE :nom OR CONCAT(p.firstName, ' ', p.lastName) LIKE :nom")->setParameter('nom', $motif)->setParameter('alias', mb_strtoupper($motif));
        }
        if (null !== $idRole) {
            $requete->andWhere(':role MEMBER OF p.roles')->setParameter('role', $idRole);
        }

        return $requete;
    }

    /** Pourquoi ce nom ne peut pas être donné à cette personne (null : une nouvelle). */
    public function refusDuNom(string $nom, ?\App\Entity\Person $personne = null): string|TranslatableMessage|null
    {
        if ('' === Texte::nom($nom)) {
            return 'Enter a name.';
        }
        if (mb_strlen($nom) > 100) {
            return 'A name cannot exceed 100 characters.';
        }
        if (!Texte::estUnePersonne($nom)) {
            return t('“%nom%” is not a person’s name in the schedule.', ['%nom%' => $nom]);
        }
        foreach ($this->findAll() as $autre) {
            if ($autre !== $personne && $autre->answersTo($nom)) {
                return t('“%nom%” already means %autre%. Two people cannot have the same name: add an initial.', ['%nom%' => $nom, '%autre%' => $autre->getName()]);
            }
        }

        return null;
    }

    /**
     * Une personne au nom presque identique : sans doute une faute de frappe.
     * Compte aussi les personnes créées mais pas encore enregistrées.
     */
    public function laPlusProche(string $nom): ?\App\Entity\Person
    {
        $nouvelles = array_filter(
            $this->getEntityManager()->getUnitOfWork()->getScheduledEntityInsertions(),
            static fn (object $entite) => $entite instanceof \App\Entity\Person,
        );
        $cle = Texte::cle($nom);
        $meilleure = null;
        $ecartMax = max(1, intdiv(\strlen($cle), 4));
        foreach ([...$this->findAll(), ...array_values($nouvelles)] as $personne) {
            foreach ([$personne->getName(), ...$personne->getAlias()] as $connu) {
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
