<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Lien envoyé à une personne qui écrit au bot (WhatsApp ou Telegram) : il
 * ouvre ses réglages et ses prochains services. Seule l'empreinte est gardée.
 */
#[ORM\Entity]
class LienPersonnel
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Personne $personne;

    /** SHA-256 du jeton. */
    #[ORM\Column(length: 64, unique: true)]
    private string $empreinte;

    #[ORM\Column]
    private \DateTimeImmutable $creeLe;

    #[ORM\Column]
    private \DateTimeImmutable $expireLe;

    public function __construct(Personne $personne, string $empreinte, \DateTimeImmutable $creeLe, \DateTimeImmutable $expireLe)
    {
        $this->personne = $personne;
        $this->empreinte = $empreinte;
        $this->creeLe = $creeLe;
        $this->expireLe = $expireLe;
    }

    public function getPersonne(): Personne
    {
        return $this->personne;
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
        return $maintenant < $this->expireLe;
    }
}
