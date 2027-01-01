<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A volunteer offers a colleague to exchange two services: the colleague takes the requester's
 * service, the requester takes the colleague's. The colleague accepts or refuses from their page.
 */
#[ORM\Entity]
#[ORM\Table(name: 'swap_proposal')]
class SwapProposal
{
    public const PENDING = 'pending';
    public const ACCEPTED = 'accepted';
    public const REFUSED = 'refused';
    public const CANCELLED = 'cancelled';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** The service the requester gives away. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'given_id', nullable: false, onDelete: 'CASCADE')]
    private Assignment $given;

    /** The colleague's service the requester would take. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'taken_id', nullable: false, onDelete: 'CASCADE')]
    private Assignment $taken;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'requester_id', nullable: false, onDelete: 'CASCADE')]
    private Person $requester;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'colleague_id', nullable: false, onDelete: 'CASCADE')]
    private Person $colleague;

    #[ORM\Column(name: 'state', length: 10)]
    private string $state = self::PENDING;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'decided_at', nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    public function __construct(Assignment $given, Assignment $taken, \DateTimeImmutable $now)
    {
        $this->given = $given;
        $this->taken = $taken;
        $this->requester = $given->getPerson() ?? throw new \InvalidArgumentException('Nobody holds this service.');
        $this->colleague = $taken->getPerson() ?? throw new \InvalidArgumentException('Nobody holds this service.');
        $this->createdAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getGiven(): Assignment
    {
        return $this->given;
    }

    public function getTaken(): Assignment
    {
        return $this->taken;
    }

    public function getRequester(): Person
    {
        return $this->requester;
    }

    public function getColleague(): Person
    {
        return $this->colleague;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function isPending(): bool
    {
        return self::PENDING === $this->state;
    }

    /** Both services still belong to the same people, as when it was offered. */
    public function stillHolds(): bool
    {
        return $this->given->getPerson() === $this->requester && $this->taken->getPerson() === $this->colleague
            && \App\Planning\Status::Refused !== $this->given->getStatus() && \App\Planning\Status::Refused !== $this->taken->getStatus();
    }

    public function end(string $state, \DateTimeImmutable $now): void
    {
        $this->state = $state;
        $this->decidedAt = $now;
    }
}
