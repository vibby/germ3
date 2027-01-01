<?php

namespace App\Entity;

use App\Repository\InvitationRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Account creation link sent by an admin to an e-mail address: single-use,
 * valid for 24 hours. Only its fingerprint is kept.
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

    /** The record to attach the account to; otherwise, a record is created. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'person_id', nullable: true, onDelete: 'CASCADE')]
    private ?\App\Entity\Person $person;

    #[ORM\Column(name: 'invited_by', length: 100)]
    private string $invitedBy;

    /** The future coordinator's department; null: super admin. Deleting the department cancels the invitation. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'department_id', onDelete: 'CASCADE')]
    private ?\App\Entity\Department $department = null;

    #[ORM\Column(name: 'fingerprint', length: 64, unique: true)]
    private string $fingerprint;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'used_at', nullable: true)]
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
