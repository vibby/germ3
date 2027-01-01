<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A link given to a person who speaks a language, to correct its translations online without an
 * account, for a few days. Only its fingerprint is kept: the link is shown once.
 */
#[ORM\Entity]
#[ORM\Table(name: 'review_link')]
class ReviewLink
{
    public const LIFETIME = '+14 days';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'language', length: 5)]
    private string $language;

    /** Who it was given to, to find one's way ("Marie, German"); not needed. */
    #[ORM\Column(name: 'label', length: 100)]
    private string $label;

    #[ORM\Column(name: 'fingerprint', length: 64, unique: true)]
    private string $fingerprint;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at')]
    private \DateTimeImmutable $expiresAt;

    public function __construct(string $language, string $label, string $token, \DateTimeImmutable $now)
    {
        $this->language = $language;
        $this->label = $label;
        $this->fingerprint = self::fingerprint($token);
        $this->createdAt = $now;
        $this->expiresAt = $now->modify(self::LIFETIME);
    }

    public static function fingerprint(string $token): string
    {
        return hash('sha256', $token);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isValid(\DateTimeImmutable $now): bool
    {
        return $now < $this->expiresAt;
    }

    public function revoke(\DateTimeImmutable $now): void
    {
        $this->expiresAt = $now;
    }
}
