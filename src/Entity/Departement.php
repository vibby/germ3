<?php

namespace App\Entity;

use App\Repository\DepartementRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un département de l'église (son et vidéo, musique, corps pastoral…) : des
 * postes, et les responsables qui remplissent leur planning. Un responsable
 * sans département est super admin.
 */
#[ORM\Entity(repositoryClass: DepartementRepository::class)]
class Departement
{
    public const LONGUEUR_MAX = 60;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 60, unique: true)]
    private string $nom;

    public function __construct(string $nom)
    {
        $this->renommer($nom);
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
        $this->nom = mb_substr(trim($nom), 0, self::LONGUEUR_MAX);
    }
}
