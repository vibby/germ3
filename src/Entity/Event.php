<?php

namespace App\Entity;

use App\Planning\Grid\Text;
use App\Repository\EventRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A weekly appointment at a venue: Saturday morning service, Saturday
 * afternoon, Sunday, Wednesday evening… Its positions are rows of the
 * quarter's Google Sheet, whose columns are the Saturdays: the event takes
 * place "day offset" days after its column's Saturday.
 *
 * Its rows are looked for in its section of the Sheet: the one that opens on
 * the row whose label (column B) matches "section", up to the next section.
 * Without a section, the event is read at the top of the Sheet, with the
 * Saturday morning service.
 */
#[ORM\Entity(repositoryClass: \App\Repository\EventRepository::class)]
#[ORM\Table(name: 'event')]
class Event
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'label', length: 100)]
    private string $label;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'venue_id', nullable: false)]
    private \App\Entity\Venue $venue;

    /** Days after the Saturday: 0 on Saturday, 1 on Sunday, 4 on Wednesday. */
    #[ORM\Column(name: 'day_offset')]
    private int $dayOffset;

    /** "19:30", or null if the time is not set. */
    #[ORM\Column(name: 'time', length: 5, nullable: true)]
    private ?string $time;

    #[ORM\Column(name: 'sort_order')]
    private int $rank;

    /** Label of the row that opens its section of the Sheet ("EN SEMAINE", "MERCREDI*"); null: the top of the Sheet. */
    #[ORM\Column(name: 'section', length: 100, nullable: true)]
    private ?string $section;

    public function __construct(string $label, \App\Entity\Venue $venue, int $offset = 0, ?string $time = null, int $order = 0, ?string $section = null)
    {
        $this->update($label, $venue, $offset, $time, $order, $section);
    }

    public function update(string $label, \App\Entity\Venue $venue, int $offset, ?string $time, int $order, ?string $section = null): void
    {
        $this->section = null === $section || '' === trim($section) ? null : trim($section);
        $this->label = $label;
        $this->venue = $venue;
        $this->dayOffset = $offset;
        $this->time = '' === $time ? null : $time;
        $this->rank = $order;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getVenue(): \App\Entity\Venue
    {
        return $this->venue;
    }

    public function getDayOffset(): int
    {
        return $this->dayOffset;
    }

    public function getTime(): ?string
    {
        return $this->time;
    }

    public function getRank(): int
    {
        return $this->rank;
    }

    public function getSection(): ?string
    {
        return $this->section;
    }

    public function opensItsSection(string $normalizedLabel): bool
    {
        return null !== $this->section && Text::matches($this->section, $normalizedLabel);
    }

    public function sameSectionAs(self $other): bool
    {
        return Text::label($this->section ?? '') === Text::label($other->section ?? '');
    }

    /** The event's date in a Saturday's week (Y-m-d). */
    public function dateForSaturday(string $saturday): string
    {
        return 0 === $this->dayOffset ? $saturday : (new \DateTimeImmutable($saturday))->modify(sprintf('+%d days', $this->dayOffset))->format('Y-m-d');
    }

    /** The Saturday of the Sheet's column for a date of the event (Y-m-d). */
    public function saturdayOf(string $date): string
    {
        return 0 === $this->dayOffset ? $date : (new \DateTimeImmutable($date))->modify(sprintf('-%d days', $this->dayOffset))->format('Y-m-d');
    }
}
