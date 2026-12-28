<?php

namespace App\Entity;

use App\Repository\LieuRepository;
use Doctrine\ORM\Mapping as ORM;

/** Un lieu de culte : Nantes, Nord Loire, Les Brouzils. Chaque personne en a un. */
#[ORM\Entity(repositoryClass: LieuRepository::class)]
class Lieu
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100, unique: true)]
    private string $nom;

    /** Le lieu d'une personne à qui on n'en a pas encore donné. */
    #[ORM\Column(options: ['default' => false])]
    private bool $parDefaut;

    #[ORM\Column]
    private int $ordre;

    public function __construct(string $nom, int $ordre = 0, bool $parDefaut = false)
    {
        $this->nom = $nom;
        $this->ordre = $ordre;
        $this->parDefaut = $parDefaut;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNom(): string
    {
        return $this->nom;
    }

    public function renommer(string $nom): void
    {
        $this->nom = $nom;
    }

    public function estParDefaut(): bool
    {
        return $this->parDefaut;
    }

    public function getOrdre(): int
    {
        return $this->ordre;
    }
}
