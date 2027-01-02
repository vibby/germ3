<?php

namespace App\Entity;

use App\Planning\History\Channel;
use App\Planning\Status;
use App\Repository\ScheduleChangeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One change of a slot of the schedule: who was there, who is there now, with
 * which answer, and who made the change, where. The names are copied: the
 * history stays readable when a person or a position is deleted.
 */
#[ORM\Entity(repositoryClass: ScheduleChangeRepository::class)]
#[ORM\Table(name: 'schedule_change')]
#[ORM\Index(name: 'schedule_change_at', columns: ['changed_at'])]
class ScheduleChange
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'quarter_id', nullable: false, onDelete: 'CASCADE')]
    private Quarter $quarter;

    #[ORM\Column(name: 'date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $date;

    #[ORM\Column(name: 'duty_label', length: 100)]
    private string $duty;

    /** The name in the slot before, empty if it was free. */
    #[ORM\Column(name: 'name_before', length: 255)]
    private string $before;

    #[ORM\Column(name: 'name_after', length: 255)]
    private string $after;

    #[ORM\Column(name: 'status_before', length: 20, nullable: true, enumType: Status::class)]
    private ?Status $statusBefore;

    #[ORM\Column(name: 'status_after', length: 20, enumType: Status::class)]
    private Status $statusAfter;

    #[ORM\Column(name: 'channel', length: 20, enumType: Channel::class)]
    private Channel $channel;

    /** Who made the change: a coordinator, the volunteer who replied…; null for the Sheet and germ itself. */
    #[ORM\Column(name: 'actor', length: 255, nullable: true)]
    private ?string $actor;

    #[ORM\Column(name: 'changed_at')]
    private \DateTimeImmutable $at;

    public function __construct(Assignment $slot, string $before, ?Status $statusBefore, string $after, Status $statusAfter, Channel $channel, ?string $actor)
    {
        $this->quarter = $slot->getQuarter();
        $this->date = $slot->getDate();
        $this->duty = mb_substr($slot->getDuty()->getLabel(), 0, 100);
        $this->before = mb_substr($before, 0, 255);
        $this->after = mb_substr($after, 0, 255);
        $this->statusBefore = $statusBefore;
        $this->statusAfter = $statusAfter;
        $this->channel = $channel;
        $this->actor = null === $actor ? null : mb_substr($actor, 0, 255);
        $this->at = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getQuarter(): Quarter
    {
        return $this->quarter;
    }

    public function getDate(): \DateTimeImmutable
    {
        return $this->date;
    }

    public function getDuty(): string
    {
        return $this->duty;
    }

    public function getBefore(): string
    {
        return $this->before;
    }

    public function getAfter(): string
    {
        return $this->after;
    }

    /** Someone else is in the slot now (otherwise only the answer changed). */
    public function isNewName(): bool
    {
        return $this->before !== $this->after;
    }

    public function getStatusBefore(): ?Status
    {
        return $this->statusBefore;
    }

    public function getStatusAfter(): Status
    {
        return $this->statusAfter;
    }

    public function getChannel(): Channel
    {
        return $this->channel;
    }

    public function getActor(): ?string
    {
        return $this->actor;
    }

    public function getAt(): \DateTimeImmutable
    {
        return $this->at;
    }
}
