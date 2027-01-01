<?php

namespace App\Entity;

use App\Planning\Grid\Text;
use App\Repository\DutyRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A position of an event: a row of the Sheet (sound, preaching…), held every
 * week by one or more people of the event's venue.
 */
#[ORM\Entity(repositoryClass: \App\Repository\DutyRepository::class)]
#[ORM\Table(name: 'duty')]
class Duty
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'event_id', nullable: false)]
    private \App\Entity\Event $event;

    /** Stable id, which does not change when the position is renamed. */
    #[ORM\Column(name: 'duty_key', length: 60, unique: true)]
    private string $key;

    /** What one must be able to do; the position takes its name. */
    #[ORM\ManyToOne(cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'role_id', nullable: false)]
    private Role $role;

    /** Label of the row in column B of the Sheet; "*" at the end accepts any continuation. */
    #[ORM\Column(name: 'sheet_label', length: 100)]
    private string $sheetLabel;

    /** Nombre de personnes attendues chaque samedi. */
    #[ORM\Column(name: 'slots')]
    private int $slots;

    /** The department that fills this position; null: super admins only. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'department_id', onDelete: 'SET NULL')]
    private ?\App\Entity\Department $department = null;

    /** Display order in the schedule. */
    #[ORM\Column(name: 'sort_order')]
    private int $rank;

    /** @param Role|string $role a name creates a new role */
    public function __construct(\App\Entity\Event $event, string $key, Role|string $role, string $sheetLabel, int $slots = 1, int $order = 0)
    {
        $this->event = $event;
        $this->key = $key;
        $this->update(\is_string($role) ? new Role($role) : $role, $sheetLabel, $slots, $order);
    }

    public function getRole(): Role
    {
        return $this->role;
    }

    public function getEvent(): \App\Entity\Event
    {
        return $this->event;
    }

    public function move(\App\Entity\Event $event): void
    {
        $this->event = $event;
    }

    /** The position's date in the week of a Sheet Saturday (Y-m-d). */
    public function dateForSaturday(string $saturday): string
    {
        return $this->event->dateForSaturday($saturday);
    }

    /** The Saturday of the Sheet's column for a date of the position (Y-m-d). */
    public function saturdayOf(string $date): string
    {
        return $this->event->saturdayOf($date);
    }

    public function update(Role $role, string $sheetLabel, int $slots, int $order): void
    {
        $this->role = $role;
        $this->sheetLabel = $sheetLabel;
        $this->slots = $slots;
        $this->rank = $order;
    }

    public function getDepartment(): ?\App\Entity\Department
    {
        return $this->department;
    }

    public function setDepartment(?\App\Entity\Department $department): void
    {
        $this->department = $department;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->role->getLabel();
    }

    public function getSheetLabel(): string
    {
        return $this->sheetLabel;
    }

    public function getSlots(): int
    {
        return $this->slots;
    }

    public function getRank(): int
    {
        return $this->rank;
    }

    /** Two positions on the same row (of the same event) share each cell, in their display order. */
    public function sharesItsRowWith(self $other): bool
    {
        return $this->event->sameSectionAs($other->event)
            && Text::label($this->sheetLabel) === Text::label($other->sheetLabel);
    }

    /** Recognises the Sheet row by its normalised label (Text::label). */
    public function matches(string $normalizedLabel): bool
    {
        return Text::matches($this->sheetLabel, $normalizedLabel);
    }
}
