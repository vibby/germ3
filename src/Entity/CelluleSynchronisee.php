<?php

namespace App\Entity;

use App\Repository\CelluleSynchroniseeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Copie d'une cellule du Sheet telle qu'elle était à la dernière
 * synchronisation. Une cellule du Sheet qui en diffère a été modifiée par un
 * responsable ; l'agent n'écrit dans une cellule que si elle n'a pas changé.
 */
#[ORM\Entity(repositoryClass: CelluleSynchroniseeRepository::class)]
#[ORM\UniqueConstraint(name: 'cellule_place', columns: ['trimestre_id', 'poste_id', 'date'])]
class CelluleSynchronisee
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Trimestre $trimestre;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Poste $poste;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $date;

    #[ORM\Column(type: Types::TEXT)]
    private string $valeur = '';

    #[ORM\Column]
    private \DateTimeImmutable $majLe;

    public function __construct(Trimestre $trimestre, Poste $poste, \DateTimeImmutable $date)
    {
        $this->trimestre = $trimestre;
        $this->poste = $poste;
        $this->date = $date;
        $this->majLe = new \DateTimeImmutable();
    }

    public function correspondA(Trimestre $trimestre, Poste $poste, string $date): bool
    {
        return $this->trimestre === $trimestre && $this->poste === $poste && $this->date->format('Y-m-d') === $date;
    }

    public function getValeur(): string
    {
        return $this->valeur;
    }

    public function setValeur(string $valeur): void
    {
        $this->valeur = $valeur;
        $this->majLe = new \DateTimeImmutable();
    }
}
