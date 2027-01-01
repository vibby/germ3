<?php

namespace App\Repository;

use App\Entity\Person;
use App\Planning\Grid\Text;
use App\Support\Values;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Translation\TranslatableMessage;

use function Symfony\Component\Translation\t;

/** @extends ServiceEntityRepository<Person> */
class PersonRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Person::class);
    }

    /**
     * A page of the people list, in alphabetical order: the name (or another
     * spelling) contains the searched text, ignoring case and accents; the
     * person has the chosen role.
     *
     * @return array{people: list<Person>, total: int}
     */
    /**
     * How many people receive the assistant's messages (those with a role) in each language, most first.
     *
     * @return array<string, int> by language code, French for those who chose none
     */
    public function countByLanguage(): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('p.language AS language, COUNT(DISTINCT p.id) AS n')
            ->innerJoin('p.roles', 'r')
            ->groupBy('p.language')
            ->getQuery()->getArrayResult();
        $count = [];
        foreach ($rows as $row) {
            $language = Values::nullableString($row, 'language') ?? 'fr';
            $count[$language] = ($count[$language] ?? 0) + Values::int($row, 'n');
        }
        arsort($count);

        return $count;
    }

    /** @return array{people: list<Person>, total: int} */
    public function search(string $name, ?int $roleId, int $page, int $perPage): array
    {
        $query = $this->filtered($name, $roleId);
        $query->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage);
        $pages = new \Doctrine\ORM\Tools\Pagination\Paginator($query, fetchJoinCollection: false);

        /** @var list<Person> $people */
        $people = iterator_to_array($pages, false);

        return ['people' => $people, 'total' => \count($pages)];
    }

    /**
     * All the people of this filter, without pages (for the map).
     *
     * @return list<Person>
     */
    public function filter(string $name, ?int $roleId): array
    {
        /** @var list<Person> $people */
        $people = $this->filtered($name, $roleId)->getQuery()->getResult();

        return $people;
    }

    private function filtered(string $name, ?int $roleId): \Doctrine\ORM\QueryBuilder
    {
        $query = $this->createQueryBuilder('p')->orderBy('p.name', 'ASC');
        $name = trim($name);
        if ('' !== $name) {
            $pattern = '%'.addcslashes($name, '%_\\').'%';
            // The other spellings are JSON, compared as is: in capitals, like the Sheet.
            $query->andWhere("p.name LIKE :name OR p.alias LIKE :alias OR p.firstName LIKE :name OR p.lastName LIKE :name OR CONCAT(p.firstName, ' ', p.lastName) LIKE :name")->setParameter('name', $pattern)->setParameter('alias', mb_strtoupper($pattern));
        }
        if (null !== $roleId) {
            $query->andWhere(':role MEMBER OF p.roles')->setParameter('role', $roleId);
        }

        return $query;
    }

    /** Why this name cannot be given to this person (null: a new one). */
    public function nameRefusalFor(string $name, ?Person $person = null): string|TranslatableMessage|null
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
     * A person with an almost identical name: probably a typo.
     * Also counts people created but not yet saved.
     */
    public function nearest(string $name): ?Person
    {
        $newOnes = array_filter(
            $this->getEntityManager()->getUnitOfWork()->getScheduledEntityInsertions(),
            static fn (object $entity) => $entity instanceof Person,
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
