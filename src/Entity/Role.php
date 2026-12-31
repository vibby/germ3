<?php

namespace App\Entity;

use App\Repository\RoleRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ce qu'une personne sait faire : sonorisation, prise de parole, musique…
 * Un même rôle sert à plusieurs postes, d'événements et de lieux différents ;
 * une personne est proposée aux postes de son rôle dans son lieu.
 */
#[ORM\Entity(repositoryClass: RoleRepository::class)]
#[ORM\Table(name: 'role')]
class Role
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'libelle', length: 100, unique: true)]
    private string $label;

    public function __construct(string $libelle)
    {
        $this->label = $libelle;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function rename(string $libelle): void
    {
        $this->label = $libelle;
    }
}
