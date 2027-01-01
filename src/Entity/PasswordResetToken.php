<?php

namespace App\Entity;

use App\Repository\PasswordResetTokenRepository;
use Doctrine\ORM\Mapping as ORM;

/** "Forgotten password" link: single-use, valid for an hour. Only its fingerprint is kept. */
#[ORM\Entity(repositoryClass: \App\Repository\PasswordResetTokenRepository::class)]
#[ORM\Table(name: 'password_reset_token')]
class PasswordResetToken
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'person_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Person $person;

    #[ORM\Column(name: 'fingerprint', length: 64, unique: true)]
    private string $fingerprint;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'used_at', nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    public function __construct(\App\Entity\Person $person, string $fingerprint, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt)
    {
        $this->person = $person;
        $this->fingerprint = $fingerprint;
        $this->createdAt = $createdAt;
        $this->expiresAt = $expiresAt;
    }

    public function getPerson(): \App\Entity\Person
    {
        return $this->person;
    }

    public function isValid(\DateTimeImmutable $now): bool
    {
        return null === $this->usedAt && $now < $this->expiresAt;
    }

    public function use(\DateTimeImmutable $the): void
    {
        $this->usedAt ??= $the;
    }
}
