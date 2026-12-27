<?php

namespace App\Entity;

use App\Repository\DemandeRemplacementRepository;
use Doctrine\ORM\Mapping as ORM;

/** Après un désistement : la place proposée par WhatsApp aux personnes disponibles. */
#[ORM\Entity(repositoryClass: DemandeRemplacementRepository::class)]
class DemandeRemplacement
{
    public const EN_COURS = 'en_cours';
    public const POURVUE = 'pourvue';
    public const SANS_REPONSE = 'sans_reponse';
    public const ANNULEE = 'annulee';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Affectation $place;

    /** Qui s'est désisté. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Personne $absent;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Personne $remplacant = null;

    #[ORM\Column(length: 16)]
    private string $etat = self::EN_COURS;

    #[ORM\Column]
    private \DateTimeImmutable $creeeLe;

    /** Sans volontaire à cette heure-là, le responsable est prévenu. */
    #[ORM\Column]
    private \DateTimeImmutable $echeance;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $termineeLe = null;

    public function __construct(Affectation $place, ?Personne $absent, \DateTimeImmutable $creeeLe, \DateTimeImmutable $echeance)
    {
        $this->place = $place;
        $this->absent = $absent;
        $this->creeeLe = $creeeLe;
        $this->echeance = $echeance;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPlace(): Affectation
    {
        return $this->place;
    }

    public function getAbsent(): ?Personne
    {
        return $this->absent;
    }

    public function getRemplacant(): ?Personne
    {
        return $this->remplacant;
    }

    public function getEtat(): string
    {
        return $this->etat;
    }

    public function estEnCours(): bool
    {
        return self::EN_COURS === $this->etat;
    }

    public function getCreeeLe(): \DateTimeImmutable
    {
        return $this->creeeLe;
    }

    public function getEcheance(): \DateTimeImmutable
    {
        return $this->echeance;
    }

    public function getTermineeLe(): ?\DateTimeImmutable
    {
        return $this->termineeLe;
    }

    public function pourvoir(Personne $remplacant, \DateTimeImmutable $le): void
    {
        $this->remplacant = $remplacant;
        $this->terminer(self::POURVUE, $le);
    }

    public function terminer(string $etat, \DateTimeImmutable $le): void
    {
        $this->etat = $etat;
        $this->termineeLe = $le;
    }
}
