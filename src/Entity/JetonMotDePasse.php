<?php

namespace App\Entity;

use App\Repository\JetonMotDePasseRepository;
use Doctrine\ORM\Mapping as ORM;

/** Lien « mot de passe oublié » : à usage unique, valable une heure. Seule son empreinte est gardée. */
#[ORM\Entity(repositoryClass: JetonMotDePasseRepository::class)]
class JetonMotDePasse
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Personne $personne;

    #[ORM\Column(length: 64, unique: true)]
    private string $empreinte;

    #[ORM\Column]
    private \DateTimeImmutable $creeLe;

    #[ORM\Column]
    private \DateTimeImmutable $expireLe;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $utiliseLe = null;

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

    public function estValable(\DateTimeImmutable $maintenant): bool
    {
        return null === $this->utiliseLe && $maintenant < $this->expireLe;
    }

    public function utiliser(\DateTimeImmutable $le): void
    {
        $this->utiliseLe ??= $le;
    }
}
