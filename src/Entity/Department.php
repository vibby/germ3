<?php

namespace App\Entity;

use App\Repository\DepartmentRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un département de l'église (son et vidéo, musique, corps pastoral…) : des
 * postes, et les responsables qui remplissent leur planning. Un responsable
 * sans département est super admin.
 */
#[ORM\Entity(repositoryClass: \App\Repository\DepartmentRepository::class)]
#[ORM\Table(name: 'departement')]
class Department
{
    public const MAX_LENGTH = 60;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'nom', length: 60, unique: true)]
    private string $name;

    public function __construct(string $name)
    {
        $this->rename($name);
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
        $this->name = mb_substr(trim($name), 0, self::MAX_LENGTH);
    }
}
