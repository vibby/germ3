<?php

namespace App\Entity;

use App\Repository\InvitationRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Lien de création de compte envoyé par un admin à une adresse e-mail :
 * à usage unique, valable 24 heures. Seule son empreinte est gardée.
 */
#[ORM\Entity(repositoryClass: InvitationRepository::class)]
class Invitation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $email;

    /** La fiche à laquelle rattacher le compte ; sinon, une fiche est créée. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Personne $personne;

    #[ORM\Column(length: 100)]
    private string $invitePar;

    /** Le département du futur responsable ; null : super admin. Supprimer le département annule l'invitation. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?Departement $departement = null;

    #[ORM\Column(length: 64, unique: true)]
    private string $empreinte;

    #[ORM\Column]
    private \DateTimeImmutable $creeLe;

    #[ORM\Column]
    private \DateTimeImmutable $expireLe;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $utiliseLe = null;

    public function __construct(string $email, ?Personne $personne, string $invitePar, string $empreinte, \DateTimeImmutable $creeLe, \DateTimeImmutable $expireLe)
    {
        $this->email = $email;
        $this->personne = $personne;
        $this->invitePar = $invitePar;
        $this->empreinte = $empreinte;
        $this->creeLe = $creeLe;
        $this->expireLe = $expireLe;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDepartement(): ?Departement
    {
        return $this->departement;
    }

    public function setDepartement(?Departement $departement): void
    {
        $this->departement = $departement;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getPersonne(): ?Personne
    {
        return $this->personne;
    }

    public function getInvitePar(): string
    {
        return $this->invitePar;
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
        return null === $this->utiliseLe && $maintenant < $this->expireLe;
    }

    public function utiliser(\DateTimeImmutable $le): void
    {
        $this->utiliseLe ??= $le;
    }
}
