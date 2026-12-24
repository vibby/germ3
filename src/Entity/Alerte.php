<?php

namespace App\Entity;

use App\Repository\AlerteRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Un point que le responsable doit regarder. */
#[ORM\Entity(repositoryClass: AlerteRepository::class)]
class Alerte
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?Trimestre $trimestre;

    #[ORM\Column(type: Types::TEXT)]
    private string $message;

    #[ORM\Column]
    private \DateTimeImmutable $creeeLe;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $traiteeLe = null;

    public function __construct(?Trimestre $trimestre, string $message)
    {
        $this->trimestre = $trimestre;
        $this->message = $message;
        $this->creeeLe = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTrimestre(): ?Trimestre
    {
        return $this->trimestre;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getCreeeLe(): \DateTimeImmutable
    {
        return $this->creeeLe;
    }

    public function estTraitee(): bool
    {
        return null !== $this->traiteeLe;
    }

    public function traiter(): void
    {
        $this->traiteeLe = new \DateTimeImmutable();
    }
}
