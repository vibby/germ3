<?php

namespace App\Repository;

use App\Entity\Person;
use App\Planning\Grid\Text;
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
    public function search(string $name, ?int $roleId, int $page, int $perPage): array
    {
        $query = $this->filtered($name, $roleId);
        $query->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage);
        $pages = new \Doctrine\ORM\Tools\Pagination\Paginator($query, fetchJoinCollection: false);

        return ['people' => iterator_to_array($pages, false), 'total' => \count($pages)];
    }

    /** Toutes les personnes de ce filtre, sans pages (pour la carte). @return list<Person> */
    public function filter(string $name, ?int $roleId): array
    {
        return $this->filtered($name, $roleId)->getQuery()->getResult();
    }

    private function filtered(string $name, ?int $roleId): \Doctrine\ORM\QueryBuilder
    {
        $query = $this->createQueryBuilder('p')->orderBy('p.name', 'ASC');
        $name = trim($name);
        if ('' !== $name) {
            $reason = '%'.addcslashes($name, '%_\\').'%';
            // Les autres orthographes sont du JSON, comparé tel quel : en majuscules, comme le Sheet.
            $query->andWhere("p.name LIKE :nom OR p.alias LIKE :alias OR p.firstName LIKE :nom OR p.lastName LIKE :nom OR CONCAT(p.firstName, ' ', p.lastName) LIKE :nom")->setParameter('nom', $reason)->setParameter('alias', mb_strtoupper($reason));
        }
        if (null !== $roleId) {
            $query->andWhere(':role MEMBER OF p.roles')->setParameter('role', $roleId);
        }

        return $query;
    }

    /** Pourquoi ce nom ne peut pas être donné à cette personne (null : une nouvelle). */
    public function nameRefusalFor(string $name, ?\App\Entity\Person $person = null): string|TranslatableMessage|null
    {
        if ('' === Text::name($name)) {
            return 'Enter a name.';
        }
        if (mb_strlen($name) > 100) {
            return 'A name cannot exceed 100 characters.';
        }
        if (!Text::isPerson($name)) {
            return t('“%name%” is not a person’s name in the schedule.', ['%name%' => $name]);
        }
        foreach ($this->findAll() as $other) {
            if ($other !== $person && $other->answersTo($name)) {
                return t('“%name%” already means %other%. Two people cannot have the same name: add an initial.', ['%name%' => $name, '%other%' => $other->getName()]);
            }
        }

        return null;
    }

    /**
     * Une personne au nom presque identique : sans doute une faute de frappe.
     * Compte aussi les personnes créées mais pas encore enregistrées.
     */
    public function nearest(string $name): ?\App\Entity\Person
    {
        $newOnes = array_filter(
            $this->getEntityManager()->getUnitOfWork()->getScheduledEntityInsertions(),
            static fn (object $entity) => $entity instanceof \App\Entity\Person,
        );
        $key = Text::key($name);
        $bestOne = null;
        $maxGap = max(1, intdiv(\strlen($key), 4));
        foreach ([...$this->findAll(), ...array_values($newOnes)] as $person) {
            foreach ([$person->getName(), ...$person->getAlias()] as $knownOne) {
                $gap = levenshtein($key, Text::key($knownOne));
                if ($gap <= $maxGap && !Text::differentInitials($key, $knownOne)) {
                    $bestOne = $person;
                    $maxGap = $gap - 1;
                }
            }
        }

        return $bestOne;
    }
}
