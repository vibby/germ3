<?php

namespace App\Entity;

use App\Repository\SyncedCellRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Copie d'une cellule du Sheet telle qu'elle était à la dernière
 * synchronisation. Une cellule du Sheet qui en diffère a été modifiée par un
 * responsable ; l'agent n'écrit dans une cellule que si elle n'a pas changé.
 */
#[ORM\Entity(repositoryClass: \App\Repository\SyncedCellRepository::class)]
#[ORM\Table(name: 'cellule_synchronisee')]
#[ORM\UniqueConstraint(name: 'cellule_place', columns: ['trimestre_id', 'poste_id', 'date'])]
class SyncedCell
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'trimestre_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Quarter $quarter;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'poste_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Duty $duty;

    #[ORM\Column(name: 'date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $date;

    #[ORM\Column(name: 'valeur', type: Types::TEXT)]
    private string $value = '';

    #[ORM\Column(name: 'maj_le')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(\App\Entity\Quarter $trimestre, \App\Entity\Duty $poste, \DateTimeImmutable $date)
    {
        $this->quarter = $trimestre;
        $this->duty = $poste;
        $this->date = $date;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function matches(\App\Entity\Quarter $trimestre, \App\Entity\Duty $poste, string $date): bool
    {
        return $this->quarter === $trimestre && $this->duty === $poste && $this->date->format('Y-m-d') === $date;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function setValue(string $valeur): void
    {
        $this->value = $valeur;
        $this->updatedAt = new \DateTimeImmutable();
    }
}
