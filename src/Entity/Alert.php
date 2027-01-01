<?php

namespace App\Entity;

use App\Repository\AlertRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A point the coordinator must look at. */
#[ORM\Entity(repositoryClass: \App\Repository\AlertRepository::class)]
#[ORM\Table(name: 'alert')]
class Alert
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'quarter_id', onDelete: 'CASCADE')]
    private ?\App\Entity\Quarter $quarter;

    #[ORM\Column(name: 'message', type: Types::TEXT)]
    private string $message;

    /** The position concerned: the alert also goes to its department's coordinators. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'duty_id', onDelete: 'SET NULL')]
    private ?\App\Entity\Duty $duty;

    /** The English key of the text and its values (see App\Planning\Alerts), to show it in the reader's language; null for the alerts of before. */
    #[ORM\Column(name: 'text_key', type: Types::TEXT, nullable: true)]
    private ?string $key;

    /** @var array<string, mixed>|null */
    #[ORM\Column(name: 'text_values', type: Types::JSON, nullable: true)]
    private ?array $values;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'handled_at', nullable: true)]
    private ?\DateTimeImmutable $handledAt = null;

    /**
     * @param string                    $message the text in French, for logs and the alerts of before
     * @param array<string, mixed>|null $values
     */
    public function __construct(?\App\Entity\Quarter $quarter, string $message, ?\App\Entity\Duty $duty = null, ?string $key = null, ?array $values = null)
    {
        $this->key = $key;
        $this->values = null === $key ? null : ($values ?? []);
        $this->duty = $duty;
        $this->quarter = $quarter;
        $this->message = $message;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getQuarter(): ?\App\Entity\Quarter
    {
        return $this->quarter;
    }

    public function getDuty(): ?\App\Entity\Duty
    {
        return $this->duty;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getKey(): ?string
    {
        return $this->key;
    }

    /** @return array<string, mixed> */
    public function getValues(): array
    {
        return $this->values ?? [];
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isHandled(): bool
    {
        return null !== $this->handledAt;
    }

    public function handle(): void
    {
        $this->handledAt = new \DateTimeImmutable();
    }
}
