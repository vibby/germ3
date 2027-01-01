<?php

namespace App\Entity;

use App\Repository\AvailabilityLinkRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Lien personnel vers la page des disponibilités d'un trimestre. Seule
 * l'empreinte du jeton est gardée : une copie de la base ne donne pas les liens.
 */
#[ORM\Entity(repositoryClass: \App\Repository\AvailabilityLinkRepository::class)]
#[ORM\Table(name: 'lien_disponibilites')]
class AvailabilityLink
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'personne_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Person $person;

    /** « 2027-T2 » */
    #[ORM\Column(name: 'periode', length: 7)]
    private string $period;

    /** SHA-256 du jeton. */
    #[ORM\Column(name: 'empreinte', length: 64, unique: true)]
    private string $fingerprint;

    #[ORM\Column(name: 'cree_le')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expire_le')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'revoque_le', nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    public function __construct(\App\Entity\Person $person, string $period, string $fingerprint, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt)
    {
        $this->person = $person;
        $this->period = $period;
        $this->fingerprint = $fingerprint;
        $this->createdAt = $createdAt;
        $this->expiresAt = $expiresAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPerson(): \App\Entity\Person
    {
        return $this->person;
    }

    public function getPeriod(): string
    {
        return $this->period;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isValid(\DateTimeImmutable $now): bool
    {
        return null === $this->revokedAt && $now < $this->expiresAt;
    }

    public function revoke(\DateTimeImmutable $the): void
    {
        $this->revokedAt ??= $the;
    }
}
