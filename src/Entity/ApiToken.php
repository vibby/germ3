<?php

namespace App\Entity;

use App\Repository\ApiTokenRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Personal API access token, created by a coordinator for a script or an
 * application: read-only, or with write access too. It gives its holder's
 * rights, no more. Only its fingerprint is kept: the token is shown only once.
 */
#[ORM\Entity(repositoryClass: \App\Repository\ApiTokenRepository::class)]
#[ORM\Table(name: 'api_token')]
class ApiToken
{
    /** The start of every token: it can be recognised in a file or a message. */
    public const PREFIX = 'germ_';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** The holder; deleting their record deletes their tokens. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'person_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Person $person;

    /** What it is for, to find one's way ("Dashboard"). */
    #[ORM\Column(name: 'name', length: 100)]
    private string $name;

    #[ORM\Column(name: 'fingerprint', length: 64, unique: true)]
    private string $fingerprint;

    /** The last 4 characters, to recognise the token in the list. */
    #[ORM\Column(name: 'ending', length: 4)]
    private string $ending;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'used_at', nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    /** The token can also change the schedule and the records; otherwise read-only. */
    #[ORM\Column(name: 'can_write', options: ['default' => false])]
    private bool $canWrite = false;

    public function __construct(\App\Entity\Person $person, string $name, string $token, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt, bool $writable = false)
    {
        $this->canWrite = $writable;
        $this->person = $person;
        $this->name = $name;
        $this->fingerprint = self::fingerprint($token);
        $this->ending = substr($token, -4);
        $this->createdAt = $createdAt;
        $this->expiresAt = $expiresAt;
    }

    public static function fingerprint(string $token): string
    {
        return hash('sha256', $token);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPerson(): \App\Entity\Person
    {
        return $this->person;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getEnding(): string
    {
        return $this->ending;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getUsedAt(): ?\DateTimeImmutable
    {
        return $this->usedAt;
    }

    public function canWrite(): bool
    {
        return $this->canWrite;
    }

    public function isValid(\DateTimeImmutable $now): bool
    {
        return $now < $this->expiresAt;
    }

    public function use(\DateTimeImmutable $now): void
    {
        $this->usedAt = $now;
    }
}
