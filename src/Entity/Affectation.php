<?php

namespace App\Entity;

use App\Planning\Statut;
use App\Repository\AffectationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Une place d'un poste, un samedi. */
#[ORM\Entity(repositoryClass: AffectationRepository::class)]
#[ORM\UniqueConstraint(name: 'affectation_place', columns: ['trimestre_id', 'date', 'poste_id', 'position'])]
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
    private Poste $poste;

    /** 0 pour la première place du poste, 1 pour la deuxième… */
    #[ORM\Column]
    private int $position;

    /** Null si le nom écrit dans le Sheet ne correspond à personne de connu. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Personne $personne = null;

    /** Le nom tel qu'il est écrit dans le Sheet (ou le texte d'une note). */
    #[ORM\Column(length: 255)]
    private string $nomDansLeSheet;

    /**
     * La place porte un texte et non une personne (« Baptême », « Explorateurs »,
     * une assemblée régionale…) : elle n'est ni à pourvoir ni à rappeler.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $note = false;

    #[ORM\Column(length: 20, enumType: Statut::class)]
    private Statut $statut = Statut::Planifie;

    #[ORM\Column(length: 20)]
    private string $modifieePar = self::PAR_SHEET;

    /** Un responsable garde la personne à cette place bien qu'elle n'ait pas le poste. */
    #[ORM\Column(options: ['default' => false])]
    private bool $sansPosteAccepte = false;

    #[ORM\Column]
    private \DateTimeImmutable $modifieeLe;

    public function __construct(Trimestre $trimestre, \DateTimeImmutable $date, Poste $poste, int $position)
    {
        $this->trimestre = $trimestre;
        $this->date = $date;
        $this->poste = $poste;
        $this->position = $position;
        $this->modifieeLe = new \DateTimeImmutable();
    }

    public function placer(?Personne $personne, string $nomDansLeSheet, string $par, Statut $statut = Statut::Planifie): void
    {
        $this->personne = $personne;
        $this->nomDansLeSheet = $nomDansLeSheet;
        $this->modifieePar = $par;
        $this->statut = $statut;
        $this->sansPosteAccepte = false;
        $this->note = false;
        $this->modifieeLe = new \DateTimeImmutable();
    }

    /** La place garde ce texte tel quel, sans personne. */
    public function noter(string $texte, string $par = self::PAR_SHEET): void
    {
        $this->placer(null, $texte, $par);
        $this->note = true;
    }

    public function estUneNote(): bool
    {
        return $this->note;
    }

    public function accepterSansPoste(): void
    {
        $this->sansPosteAccepte = true;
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

    public function getPoste(): Poste
    {
        return $this->poste;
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
