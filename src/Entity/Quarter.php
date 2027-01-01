<?php

namespace App\Entity;

use App\Repository\QuarterRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A quarter = a Google Sheet file. */
#[ORM\Entity(repositoryClass: QuarterRepository::class)]
#[ORM\Table(name: 'quarter')]
class Quarter
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'label', length: 100)]
    private string $label;

    /** Null once the quarter is unlinked from its Google Sheet: the schedule then lives only in germ. */
    #[ORM\Column(name: 'spreadsheet_id', length: 100, unique: true, nullable: true)]
    private ?string $spreadsheetId;

    /**
     * date (Y-m-d) => programmes particuliers.
     *
     * @var array<string, list<string>>
     */
    #[ORM\Column(name: 'programs', type: Types::JSON)]
    private array $programs = [];

    /**
     * Saturdays read in the Sheet.
     *
     * @var list<string>
     */
    #[ORM\Column(name: 'saturdays', type: Types::JSON)]
    private array $saturdays = [];

    #[ORM\Column(name: 'last_sync', nullable: true)]
    private ?\DateTimeImmutable $lastSync = null;

    public function __construct(string $label, string $spreadsheetId)
    {
        $this->label = $label;
        $this->spreadsheetId = $spreadsheetId;
    }

    /** Accepts the Sheet's full address or its id alone. */
    public static function idFromUrl(string $address): ?string
    {
        $address = trim($address);
        if (preg_match('#/spreadsheets/d/([A-Za-z0-9_-]{20,})#', $address, $m)) {
            return $m[1];
        }

        return preg_match('/^[A-Za-z0-9_-]{20,}$/', $address) ? $address : null;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    /** @throws \LogicException unlinked quarter */
    public function getSpreadsheetId(): string
    {
        return $this->spreadsheetId ?? throw new \LogicException(sprintf('Le trimestre %s n’est plus relié à un Google Sheet.', $this->label));
    }

    public function isLinked(): bool
    {
        return null !== $this->spreadsheetId;
    }

    /** The schedule stays in germ; nothing is read from or written to the Google Sheet any more. */
    /** Links an unlinked quarter to another Google Sheet. */
    public function link(string $spreadsheetId): void
    {
        $this->spreadsheetId = $spreadsheetId;
    }

    public function unlink(): void
    {
        $this->spreadsheetId = null;
    }

    public function getUrl(): ?string
    {
        return null === $this->spreadsheetId ? null : 'https://docs.google.com/spreadsheets/d/'.$this->spreadsheetId.'/edit';
    }

    /** @return array<string, list<string>> */
    public function getPrograms(): array
    {
        return $this->programs;
    }

    /** @param array<string, list<string>> $programmes */
    public function setPrograms(array $programmes): void
    {
        $this->programs = $programmes;
    }

    /** @return list<string> */
    public function getSaturdays(): array
    {
        return $this->saturdays;
    }

    /** @param array<string> $saturdays */
    public function setSaturdays(array $saturdays): void
    {
        $this->saturdays = array_values($saturdays);
    }

    public function getLastSync(): ?\DateTimeImmutable
    {
        return $this->lastSync;
    }

    public function setLastSync(\DateTimeImmutable $date): void
    {
        $this->lastSync = $date;
    }
}
