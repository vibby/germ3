<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Lien envoyé à une personne qui écrit au bot (WhatsApp ou Telegram) : il
 * ouvre ses réglages et ses prochains services. Seule l'empreinte est gardée.
 */
#[ORM\Entity]
#[ORM\Table(name: 'lien_personnel')]
class PersonalLink
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'personne_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Person $person;

    /** SHA-256 du jeton. */
    #[ORM\Column(name: 'empreinte', length: 64, unique: true)]
    private string $fingerprint;

    #[ORM\Column(name: 'cree_le')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expire_le')]
    private \DateTimeImmutable $expiresAt;

    public function __construct(\App\Entity\Person $personne, string $empreinte, \DateTimeImmutable $creeLe, \DateTimeImmutable $expireLe)
    {
        $this->person = $personne;
        $this->fingerprint = $empreinte;
        $this->createdAt = $creeLe;
        $this->expiresAt = $expireLe;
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

    public function isValid(\DateTimeImmutable $maintenant): bool
    {
        return $maintenant < $this->expiresAt;
    }
}
