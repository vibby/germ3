<?php

namespace App\Entity;

use App\Repository\AlertRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Un point que le responsable doit regarder. */
#[ORM\Entity(repositoryClass: \App\Repository\AlertRepository::class)]
#[ORM\Table(name: 'alerte')]
class Alert
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'trimestre_id', onDelete: 'CASCADE')]
    private ?\App\Entity\Quarter $quarter;

    #[ORM\Column(name: 'message', type: Types::TEXT)]
    private string $message;

    /** Le poste concerné : l'alerte va aussi aux responsables de son département. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'poste_id', onDelete: 'SET NULL')]
    private ?\App\Entity\Duty $duty;

    #[ORM\Column(name: 'creee_le')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'traitee_le', nullable: true)]
    private ?\DateTimeImmutable $handledAt = null;

    public function __construct(?\App\Entity\Quarter $trimestre, string $message, ?\App\Entity\Duty $poste = null)
    {
        $this->duty = $poste;
        $this->quarter = $trimestre;
        $this->message = $message;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getQuarter(): ?\App\Entity\Quarter
    {
        return $this->quarter;
    }

    public function getDuty(): ?\App\Entity\Duty
    {
        return $this->duty;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isHandled(): bool
    {
        return null !== $this->handledAt;
    }

    public function handle(): void
    {
        $this->handledAt = new \DateTimeImmutable();
    }
}
