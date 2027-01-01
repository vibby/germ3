<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A correction proposed through a review link: for a message (its code) or a short sentence (its
 * English key). A super admin accepts it, which publishes it, or refuses it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'translation_proposal')]
class TranslationProposal
{
    public const MESSAGE = 'message';
    public const SENTENCE = 'sentence';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'review_link_id', nullable: false, onDelete: 'CASCADE')]
    private ReviewLink $link;

    /** message or sentence */
    #[ORM\Column(name: 'kind', length: 10)]
    private string $kind;

    /** The message's code, or the sentence's English key. */
    #[ORM\Column(name: 'target', type: Types::TEXT)]
    private string $target;

    /** The text when it was proposed, to see what changed. */
    #[ORM\Column(name: 'previous_text', type: Types::TEXT)]
    private string $previous;

    #[ORM\Column(name: 'proposed_text', type: Types::TEXT)]
    private string $proposed;

    #[ORM\Column(name: 'comment', type: Types::TEXT, nullable: true)]
    private ?string $comment;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'decided_at', nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(name: 'accepted', nullable: true)]
    private ?bool $accepted = null;

    public function __construct(ReviewLink $link, string $kind, string $target, string $previous, string $proposed, ?string $comment, \DateTimeImmutable $now)
    {
        $this->link = $link;
        $this->kind = $kind;
        $this->target = $target;
        $this->previous = $previous;
        $this->proposed = $proposed;
        $this->comment = $comment;
        $this->createdAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLink(): ReviewLink
    {
        return $this->link;
    }

    public function getLanguage(): string
    {
        return $this->link->getLanguage();
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getTarget(): string
    {
        return $this->target;
    }

    public function getPrevious(): string
    {
        return $this->previous;
    }

    public function getProposed(): string
    {
        return $this->proposed;
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isPending(): bool
    {
        return null === $this->decidedAt;
    }

    public function decide(bool $accepted, \DateTimeImmutable $now): void
    {
        $this->accepted = $accepted;
        $this->decidedAt = $now;
    }
}
