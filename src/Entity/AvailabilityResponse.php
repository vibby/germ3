<?php

namespace App\Entity;

use App\Repository\AvailabilityResponseRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ce qu'une personne a répondu pour un trimestre : les samedis où elle n'est
 * pas disponible, et ceux où elle ne sait pas encore. Les autres samedis, et
 * sans réponse tous les samedis, elle est disponible.
 */
#[ORM\Entity(repositoryClass: \App\Repository\AvailabilityResponseRepository::class)]
#[ORM\Table(name: 'reponse_disponibilites')]
#[ORM\UniqueConstraint(name: 'reponse_unique', columns: ['personne_id', 'periode'])]
class AvailabilityResponse
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'personne_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Person $person;

    /** « 2027-T2 » */
    #[ORM\Column(name: 'periode', length: 7)]
    private string $period;

    /** @var list<string> Y-m-d */
    #[ORM\Column(name: 'indisponible', type: Types::JSON)]
    private array $unavailable = [];

    /** Samedis « je ne sais pas encore ». @var ?list<string> Y-m-d */
    #[ORM\Column(name: 'incertain', type: Types::JSON, nullable: true)]
    private ?array $uncertain = null;

    public const AVAILABLE = 'oui';
    public const UNAVAILABLE = 'non';
    public const UNCERTAIN = 'peut_etre';

    #[ORM\Column(name: 'repondu_le')]
    private \DateTimeImmutable $answeredAt;

    public function __construct(\App\Entity\Person $person, string $period)
    {
        $this->person = $person;
        $this->period = $period;
        $this->answeredAt = new \DateTimeImmutable();
    }

    public function getPerson(): \App\Entity\Person
    {
        return $this->person;
    }

    public function getPeriod(): string
    {
        return $this->period;
    }

    /** @return list<string> */
    public function getUnavailable(): array
    {
        return $this->unavailable;
    }

    /** @return list<string> */
    public function getUncertain(): array
    {
        return $this->uncertain ?? [];
    }

    /**
     * @param list<string> $unavailableOne
     * @param list<string> $uncertain
     */
    public function answer(array $unavailableOne, \DateTimeImmutable $the, array $uncertain = []): void
    {
        $this->unavailable = self::sort($unavailableOne);
        $this->uncertain = self::sort(array_diff($uncertain, $this->unavailable));
        $this->answeredAt = $the;
    }

    /** @return self::AVAILABLE|self::UNAVAILABLE|self::UNCERTAIN */
    public function state(string $saturday): string
    {
        return match (true) {
            \in_array($saturday, $this->unavailable, true) => self::UNAVAILABLE,
            \in_array($saturday, $this->getUncertain(), true) => self::UNCERTAIN,
            default => self::AVAILABLE,
        };
    }

    public function isUncertain(string $saturday): bool
    {
        return self::UNCERTAIN === $this->state($saturday);
    }

    /**
     * @param array<string> $saturdays
     *
     * @return list<string>
     */
    private static function sort(array $saturdays): array
    {
        $saturdays = array_values(array_unique($saturdays));
        sort($saturdays);

        return $saturdays;
    }

    public function getAnsweredAt(): \DateTimeImmutable
    {
        return $this->answeredAt;
    }

    /** Faux seulement pour « pas disponible » : « je ne sais pas encore » reste possible. */
    public function isAvailable(string $saturday): bool
    {
        return !\in_array($saturday, $this->unavailable, true);
    }
}
