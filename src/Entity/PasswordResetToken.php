<?php

namespace App\Entity;

use App\Repository\PasswordResetTokenRepository;
use Doctrine\ORM\Mapping as ORM;

/** Lien « mot de passe oublié » : à usage unique, valable une heure. Seule son empreinte est gardée. */
#[ORM\Entity(repositoryClass: \App\Repository\PasswordResetTokenRepository::class)]
#[ORM\Table(name: 'jeton_mot_de_passe')]
class PasswordResetToken
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'personne_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Person $person;

    #[ORM\Column(name: 'empreinte', length: 64, unique: true)]
    private string $fingerprint;

    #[ORM\Column(name: 'cree_le')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expire_le')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'utilise_le', nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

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

    public function isValid(\DateTimeImmutable $maintenant): bool
    {
        return null === $this->usedAt && $maintenant < $this->expiresAt;
    }

    public function use(\DateTimeImmutable $le): void
    {
        $this->usedAt ??= $le;
    }
}
