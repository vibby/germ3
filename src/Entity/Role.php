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
class Role
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100, unique: true)]
    private string $libelle;

    public function __construct(string $libelle)
    {
        $this->libelle = $libelle;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLibelle(): string
    {
        return $this->libelle;
    }

    public function renommer(string $libelle): void
    {
        $this->libelle = $libelle;
    }
}
