<?php

namespace App\Entity;

use App\Repository\InvitationRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Lien de création de compte envoyé par un admin à une adresse e-mail :
 * à usage unique, valable 24 heures. Seule son empreinte est gardée.
 */
#[ORM\Entity(repositoryClass: InvitationRepository::class)]
#[ORM\Table(name: 'invitation')]
class Invitation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'email', length: 180)]
    private string $email;

    /** La fiche à laquelle rattacher le compte ; sinon, une fiche est créée. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'personne_id', nullable: true, onDelete: 'CASCADE')]
    private ?\App\Entity\Person $person;

    #[ORM\Column(name: 'invite_par', length: 100)]
    private string $invitedBy;

    /** Le département du futur responsable ; null : super admin. Supprimer le département annule l'invitation. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'departement_id', onDelete: 'CASCADE')]
    private ?\App\Entity\Department $department = null;

    #[ORM\Column(name: 'empreinte', length: 64, unique: true)]
    private string $fingerprint;

    #[ORM\Column(name: 'cree_le')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expire_le')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'utilise_le', nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    public function __construct(string $email, ?\App\Entity\Person $person, string $invitedBy, string $fingerprint, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt)
    {
        $this->email = $email;
        $this->person = $person;
        $this->invitedBy = $invitedBy;
        $this->fingerprint = $fingerprint;
        $this->createdAt = $createdAt;
        $this->expiresAt = $expiresAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDepartment(): ?\App\Entity\Department
    {
        return $this->department;
    }

    public function setDepartment(?\App\Entity\Department $department): void
    {
        $this->department = $department;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getPerson(): ?\App\Entity\Person
    {
        return $this->person;
    }

    public function getInvitedBy(): string
    {
        return $this->invitedBy;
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
        return null === $this->usedAt && $now < $this->expiresAt;
    }

    public function use(\DateTimeImmutable $the): void
    {
        $this->usedAt ??= $the;
    }
}
