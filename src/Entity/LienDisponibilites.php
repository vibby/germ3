<?php

namespace App\Entity;

use App\Repository\LienDisponibilitesRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Lien personnel vers la page des disponibilités d'un trimestre. Seule
 * l'empreinte du jeton est gardée : une copie de la base ne donne pas les liens.
 */
#[ORM\Entity(repositoryClass: LienDisponibilitesRepository::class)]
class LienDisponibilites
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Personne $personne;

    /** « 2027-T2 » */
    #[ORM\Column(length: 7)]
    private string $periode;

    /** SHA-256 du jeton. */
    #[ORM\Column(length: 64, unique: true)]
    private string $empreinte;

    #[ORM\Column]
    private \DateTimeImmutable $creeLe;

    #[ORM\Column]
    private \DateTimeImmutable $expireLe;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revoqueLe = null;

    public function __construct(Personne $personne, string $periode, string $empreinte, \DateTimeImmutable $creeLe, \DateTimeImmutable $expireLe)
    {
        $this->personne = $personne;
        $this->periode = $periode;
        $this->empreinte = $empreinte;
        $this->creeLe = $creeLe;
        $this->expireLe = $expireLe;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPersonne(): Personne
    {
        return $this->personne;
    }

    public function getPeriode(): string
    {
        return $this->periode;
    }

    public function getCreeLe(): \DateTimeImmutable
    {
        return $this->creeLe;
    }

    public function getExpireLe(): \DateTimeImmutable
    {
        return $this->expireLe;
    }

    public function estValable(\DateTimeImmutable $maintenant): bool
    {
        return null === $this->revoqueLe && $maintenant < $this->expireLe;
    }

    public function revoquer(\DateTimeImmutable $le): void
    {
        $this->revoqueLe ??= $le;
    }
}
