<?php

namespace App\Entity;

use App\Planning\Status;
use App\Repository\AssignmentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A slot of a position, on a Saturday. */
#[ORM\Entity(repositoryClass: AssignmentRepository::class)]
#[ORM\Table(name: 'assignment')]
#[ORM\UniqueConstraint(name: 'assignment_slot', columns: ['quarter_id', 'date', 'duty_id', 'position'])]
class Assignment
{
    public const BY_SHEET = 'sheet';
    public const BY_AGENT = 'agent';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'quarter_id', nullable: false, onDelete: 'CASCADE')]
    private Quarter $quarter;

    #[ORM\Column(name: 'date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $date;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'duty_id', nullable: false, onDelete: 'CASCADE')]
    private Duty $duty;

    /** 0 for the position's first slot, 1 for the second… */
    #[ORM\Column(name: 'position')]
    private int $position;

    /** Null if the name written in the Sheet matches nobody known. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'person_id', onDelete: 'SET NULL')]
    private ?Person $person = null;

    /** The name as written in the Sheet (or the text of a note). */
    #[ORM\Column(name: 'name_in_sheet', length: 255)]
    private string $nameInSheet;

    /**
     * The slot carries a text and not a person ("Baptême", "Explorateurs",
     * a regional assembly…): it is neither to fill nor to remind.
     */
    #[ORM\Column(name: 'note', options: ['default' => false])]
    private bool $note = false;

    #[ORM\Column(name: 'status', length: 20, enumType: Status::class)]
    private Status $status = Status::Planned;

    #[ORM\Column(name: 'modified_by', length: 20)]
    private string $modifiedBy = self::BY_SHEET;

    /** A coordinator keeps the person in this slot although they do not hold the position. */
    #[ORM\Column(name: 'accepted_without_duty', options: ['default' => false])]
    private bool $acceptedWithoutDuty = false;

    #[ORM\Column(name: 'modified_at')]
    private \DateTimeImmutable $modifiedAt;

    /** Not stored: read at the first import of its quarter or position, it is not a change for the history. */
    private bool $imported = false;

    public function __construct(Quarter $quarter, \DateTimeImmutable $date, Duty $duty, int $position)
    {
        $this->quarter = $quarter;
        $this->date = $date;
        $this->duty = $duty;
        $this->position = $position;
        $this->modifiedAt = new \DateTimeImmutable();
    }

    public function assign(?Person $person, string $nameInSheet, string $by, Status $status = Status::Planned): void
    {
        $this->person = $person;
        $this->nameInSheet = $nameInSheet;
        $this->modifiedBy = $by;
        $this->status = $status;
        $this->acceptedWithoutDuty = false;
        $this->note = false;
        $this->modifiedAt = new \DateTimeImmutable();
    }

    /** The slot keeps this text as it is, without a person. */
    public function setNote(string $text, string $by = self::BY_SHEET): void
    {
        $this->assign(null, $text, $by);
        $this->note = true;
    }

    public function isNote(): bool
    {
        return $this->note;
    }

    public function markImported(): void
    {
        $this->imported = true;
    }

    /** Once: the recorder of the history asks at the flush, the changes after it count. */
    public function wasImported(): bool
    {
        $imported = $this->imported;
        $this->imported = false;

        return $imported;
    }

    public function acceptWithoutDuty(): void
    {
        $this->acceptedWithoutDuty = true;
    }

    /** A name that stayed unknown turns out to be this person. */
    public function recognize(Person $person): void
    {
        $this->person = $person;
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

    public function getDuty(): Duty
    {
        return $this->duty;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getPerson(): ?Person
    {
        return $this->person;
    }

    public function getNameInSheet(): string
    {
        return $this->nameInSheet;
    }

    public function getStatus(): Status
    {
        return $this->status;
    }

    public function setStatus(Status $status): void
    {
        $this->status = $status;
        $this->modifiedAt = new \DateTimeImmutable();
    }

    public function getModifiedBy(): string
    {
        return $this->modifiedBy;
    }

    public function getModifiedAt(): \DateTimeImmutable
    {
        return $this->modifiedAt;
    }
}
