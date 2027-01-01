<?php

namespace App\Entity;

use App\Repository\VenueRepository;
use Doctrine\ORM\Mapping as ORM;

/** A place of worship: Nantes, Nord Loire, Les Brouzils. Each person has one. */
#[ORM\Entity(repositoryClass: \App\Repository\VenueRepository::class)]
#[ORM\Table(name: 'venue')]
class Venue
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'name', length: 100, unique: true)]
    private string $name;

    /** The venue of a person who has not been given one yet. */
    #[ORM\Column(name: 'is_default', options: ['default' => false])]
    private bool $isDefault;

    #[ORM\Column(name: 'sort_order')]
    private int $rank;

    public function __construct(string $name, int $order = 0, bool $byDefault = false)
    {
        $this->name = $name;
        $this->rank = $order;
        $this->isDefault = $byDefault;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function getRank(): int
    {
        return $this->rank;
    }
}
