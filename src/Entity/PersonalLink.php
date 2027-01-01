<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Link sent to a person who writes to the bot (WhatsApp or Telegram): it
 * opens their settings and their next services. Only the fingerprint is kept.
 */
#[ORM\Entity]
#[ORM\Table(name: 'personal_link')]
class PersonalLink
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'person_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Person $person;

    /** SHA-256 of the token. */
    #[ORM\Column(name: 'fingerprint', length: 64, unique: true)]
    private string $fingerprint;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at')]
    private \DateTimeImmutable $expiresAt;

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
        return $now < $this->expiresAt;
    }
}
