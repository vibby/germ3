<?php

namespace App\Entity;

use App\Repository\VenueRepository;
use Doctrine\ORM\Mapping as ORM;

/** Un lieu de culte : Nantes, Nord Loire, Les Brouzils. Chaque personne en a un. */
#[ORM\Entity(repositoryClass: \App\Repository\VenueRepository::class)]
#[ORM\Table(name: 'lieu')]
class Venue
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'nom', length: 100, unique: true)]
    private string $name;

    /** Le lieu d'une personne à qui on n'en a pas encore donné. */
    #[ORM\Column(name: 'par_defaut', options: ['default' => false])]
    private bool $isDefault;

    #[ORM\Column(name: 'ordre')]
    private int $rank;

    public function __construct(string $nom, int $ordre = 0, bool $parDefaut = false)
    {
        $this->name = $nom;
        $this->rank = $ordre;
        $this->isDefault = $parDefaut;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function rename(string $nom): void
    {
        $this->name = $nom;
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
