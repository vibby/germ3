<?php

namespace App\Entity;

use App\Planning\Statut;
use App\Repository\AssignmentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Une place d'un poste, un samedi. */
#[ORM\Entity(repositoryClass: \App\Repository\AssignmentRepository::class)]
#[ORM\Table(name: 'affectation')]
#[ORM\UniqueConstraint(name: 'affectation_place', columns: ['trimestre_id', 'date', 'poste_id', 'position'])]
class Assignment
{
    public const BY_SHEET = 'sheet';
    public const BY_AGENT = 'agent';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'trimestre_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Quarter $quarter;

    #[ORM\Column(name: 'date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $date;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'poste_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Duty $duty;

    /** 0 pour la première place du poste, 1 pour la deuxième… */
    #[ORM\Column(name: 'position')]
    private int $position;

    /** Null si le nom écrit dans le Sheet ne correspond à personne de connu. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'personne_id', onDelete: 'SET NULL')]
    private ?\App\Entity\Person $person = null;

    /** Le nom tel qu'il est écrit dans le Sheet (ou le texte d'une note). */
    #[ORM\Column(name: 'nom_dans_le_sheet', length: 255)]
    private string $nameInSheet;

    /**
     * La place porte un texte et non une personne (« Baptême », « Explorateurs »,
     * une assemblée régionale…) : elle n'est ni à pourvoir ni à rappeler.
     */
    #[ORM\Column(name: 'note', options: ['default' => false])]
    private bool $note = false;

    #[ORM\Column(name: 'statut', length: 20, enumType: Statut::class)]
    private Statut $status = Statut::Planifie;

    #[ORM\Column(name: 'modifiee_par', length: 20)]
    private string $modifiedBy = self::BY_SHEET;

    /** Un responsable garde la personne à cette place bien qu'elle n'ait pas le poste. */
    #[ORM\Column(name: 'sans_poste_accepte', options: ['default' => false])]
    private bool $acceptedWithoutDuty = false;

    #[ORM\Column(name: 'modifiee_le')]
    private \DateTimeImmutable $modifiedAt;

    public function __construct(\App\Entity\Quarter $trimestre, \DateTimeImmutable $date, \App\Entity\Duty $poste, int $position)
    {
        $this->quarter = $trimestre;
        $this->date = $date;
        $this->duty = $poste;
        $this->position = $position;
        $this->modifiedAt = new \DateTimeImmutable();
    }

    public function assign(?\App\Entity\Person $personne, string $nomDansLeSheet, string $par, Statut $statut = Statut::Planifie): void
    {
        $this->person = $personne;
        $this->nameInSheet = $nomDansLeSheet;
        $this->modifiedBy = $par;
        $this->status = $statut;
        $this->acceptedWithoutDuty = false;
        $this->note = false;
        $this->modifiedAt = new \DateTimeImmutable();
    }

    /** La place garde ce texte tel quel, sans personne. */
    public function setNote(string $texte, string $par = self::BY_SHEET): void
    {
        $this->assign(null, $texte, $par);
        $this->note = true;
    }

    public function isNote(): bool
    {
        return $this->note;
    }

    public function acceptWithoutDuty(): void
    {
        $this->acceptedWithoutDuty = true;
    }

    /** Un nom resté inconnu correspond finalement à cette personne. */
    public function recognize(\App\Entity\Person $personne): void
    {
        $this->person = $personne;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getQuarter(): \App\Entity\Quarter
    {
        return $this->quarter;
    }

    public function getDate(): \DateTimeImmutable
    {
        return $this->date;
    }

    public function getDuty(): \App\Entity\Duty
    {
        return $this->duty;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getPerson(): ?\App\Entity\Person
    {
        return $this->person;
    }

    public function getNameInSheet(): string
    {
        return $this->nameInSheet;
    }

    public function getStatus(): Statut
    {
        return $this->status;
    }

    public function setStatus(Statut $statut): void
    {
        $this->status = $statut;
        $this->modifiedAt = new \DateTimeImmutable();
    }

    public function getModifiedBy(): string
    {
        return $this->modifiedBy;
    }

    public function getModifiedAt(): \DateTimeImmutable
    {
        return $this->modifiedAt;
    }
}
