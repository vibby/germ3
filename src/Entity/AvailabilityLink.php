<?php

namespace App\Entity;

use App\Repository\AvailabilityLinkRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Personal link to a quarter's availability page. Only the token's
 * fingerprint is kept: a copy of the database does not give the links.
 */
#[ORM\Entity(repositoryClass: \App\Repository\AvailabilityLinkRepository::class)]
#[ORM\Table(name: 'availability_link')]
class AvailabilityLink
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'person_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Person $person;

    /** « 2027-T2 » */
    #[ORM\Column(name: 'period', length: 7)]
    private string $period;

    /** SHA-256 of the token. */
    #[ORM\Column(name: 'fingerprint', length: 64, unique: true)]
    private string $fingerprint;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'revoked_at', nullable: true)]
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
