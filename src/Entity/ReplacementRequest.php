<?php

namespace App\Entity;

use App\Repository\ReplacementRequestRepository;
use Doctrine\ORM\Mapping as ORM;

/** Après un désistement : la place proposée par WhatsApp aux personnes disponibles. */
#[ORM\Entity(repositoryClass: \App\Repository\ReplacementRequestRepository::class)]
#[ORM\Table(name: 'demande_remplacement')]
class ReplacementRequest
{
    public const OPEN = 'en_cours';
    public const FILLED = 'pourvue';
    public const UNANSWERED = 'sans_reponse';
    public const CANCELLED = 'annulee';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'place_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Assignment $assignment;

    /** Qui s'est désisté. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'absent_id', nullable: true, onDelete: 'SET NULL')]
    private ?\App\Entity\Person $absentee;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'remplacant_id', nullable: true, onDelete: 'SET NULL')]
    private ?\App\Entity\Person $replacement = null;

    #[ORM\Column(name: 'etat', length: 16)]
    private string $state = self::OPEN;

    #[ORM\Column(name: 'creee_le')]
    private \DateTimeImmutable $createdAt;

    /** Sans volontaire à cette heure-là, le responsable est prévenu. */
    #[ORM\Column(name: 'echeance')]
    private \DateTimeImmutable $deadline;

    #[ORM\Column(name: 'terminee_le', nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    public function __construct(\App\Entity\Assignment $slot, ?\App\Entity\Person $absent, \DateTimeImmutable $createdOn, \DateTimeImmutable $dueDate)
    {
        $this->assignment = $slot;
        $this->absentee = $absent;
        $this->createdAt = $createdOn;
        $this->deadline = $dueDate;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAssignment(): \App\Entity\Assignment
    {
        return $this->assignment;
    }

    public function getAbsentee(): ?\App\Entity\Person
    {
        return $this->absentee;
    }

    public function getReplacement(): ?\App\Entity\Person
    {
        return $this->replacement;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function isOpen(): bool
    {
        return self::OPEN === $this->state;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getDeadline(): \DateTimeImmutable
    {
        return $this->deadline;
    }

    public function getEndedAt(): ?\DateTimeImmutable
    {
        return $this->endedAt;
    }

    public function fill(\App\Entity\Person $replacement, \DateTimeImmutable $the): void
    {
        $this->replacement = $replacement;
        $this->end(self::FILLED, $the);
    }

    public function end(string $state, \DateTimeImmutable $the): void
    {
        $this->state = $state;
        $this->endedAt = $the;
    }
}
