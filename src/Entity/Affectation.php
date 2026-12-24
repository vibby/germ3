<?php

namespace App\Entity;

use App\Planning\Statut;
use App\Repository\AffectationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Une place d'un rôle, un samedi. */
#[ORM\Entity(repositoryClass: AffectationRepository::class)]
#[ORM\UniqueConstraint(name: 'affectation_place', columns: ['trimestre_id', 'date', 'role_id', 'position'])]
class Affectation
{
    public const PAR_SHEET = 'sheet';
    public const PAR_AGENT = 'agent';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Trimestre $trimestre;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $date;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Role $role;

    /** 0 pour la première place du rôle, 1 pour la deuxième… */
    #[ORM\Column]
    private int $position;

    /** Null si le nom écrit dans le Sheet ne correspond à personne de connu. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Personne $personne = null;

    /** Le nom tel qu'il est écrit dans le Sheet. */
    #[ORM\Column(length: 100)]
    private string $nomDansLeSheet;

    #[ORM\Column(length: 20, enumType: Statut::class)]
    private Statut $statut = Statut::Planifie;

    #[ORM\Column(length: 20)]
    private string $modifieePar = self::PAR_SHEET;

    /** Un responsable garde la personne à cette place bien qu'elle n'ait pas le rôle. */
    #[ORM\Column(options: ['default' => false])]
    private bool $sansRoleAccepte = false;

    #[ORM\Column]
    private \DateTimeImmutable $modifieeLe;

    public function __construct(Trimestre $trimestre, \DateTimeImmutable $date, Role $role, int $position)
    {
        $this->trimestre = $trimestre;
        $this->date = $date;
        $this->role = $role;
        $this->position = $position;
        $this->modifieeLe = new \DateTimeImmutable();
    }

    public function placer(?Personne $personne, string $nomDansLeSheet, string $par, Statut $statut = Statut::Planifie): void
    {
        $this->personne = $personne;
        $this->nomDansLeSheet = $nomDansLeSheet;
        $this->modifieePar = $par;
        $this->statut = $statut;
        $this->sansRoleAccepte = false;
        $this->modifieeLe = new \DateTimeImmutable();
    }

    public function accepterSansRole(): void
    {
        $this->sansRoleAccepte = true;
    }

    /** Un nom resté inconnu correspond finalement à cette personne. */
    public function reconnaitre(Personne $personne): void
    {
        $this->personne = $personne;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTrimestre(): Trimestre
    {
        return $this->trimestre;
    }

    public function getDate(): \DateTimeImmutable
    {
        return $this->date;
    }

    public function getRole(): Role
    {
        return $this->role;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getPersonne(): ?Personne
    {
        return $this->personne;
    }

    public function getNomDansLeSheet(): string
    {
        return $this->nomDansLeSheet;
    }

    public function getStatut(): Statut
    {
        return $this->statut;
    }

    public function setStatut(Statut $statut): void
    {
        $this->statut = $statut;
        $this->modifieeLe = new \DateTimeImmutable();
    }

    public function getModifieePar(): string
    {
        return $this->modifieePar;
    }

    public function getModifieeLe(): \DateTimeImmutable
    {
        return $this->modifieeLe;
    }
}
