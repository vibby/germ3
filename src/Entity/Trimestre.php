<?php

namespace App\Entity;

use App\Repository\TrimestreRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Un trimestre = un fichier Google Sheet. */
#[ORM\Entity(repositoryClass: TrimestreRepository::class)]
class Trimestre
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $libelle;

    /** Null une fois le trimestre délié de son Google Sheet : le planning ne vit plus que dans germ. */
    #[ORM\Column(length: 100, unique: true, nullable: true)]
    private ?string $spreadsheetId;

    /** date (Y-m-d) => programmes particuliers. @var array<string, list<string>> */
    #[ORM\Column(type: Types::JSON)]
    private array $programmes = [];

    /** Samedis lus dans le Sheet. @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $samedis = [];

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $derniereSynchro = null;

    public function __construct(string $libelle, string $spreadsheetId)
    {
        $this->libelle = $libelle;
        $this->spreadsheetId = $spreadsheetId;
    }

    /** Accepte l'adresse complète du Sheet ou son seul identifiant. */
    public static function identifiantDepuisAdresse(string $adresse): ?string
    {
        $adresse = trim($adresse);
        if (preg_match('#/spreadsheets/d/([A-Za-z0-9_-]{20,})#', $adresse, $m)) {
            return $m[1];
        }

        return preg_match('/^[A-Za-z0-9_-]{20,}$/', $adresse) ? $adresse : null;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLibelle(): string
    {
        return $this->libelle;
    }

    /** @throws \LogicException trimestre délié */
    public function getSpreadsheetId(): string
    {
        return $this->spreadsheetId ?? throw new \LogicException(sprintf('Le trimestre %s n’est plus relié à un Google Sheet.', $this->libelle));
    }

    public function estRelie(): bool
    {
        return null !== $this->spreadsheetId;
    }

    /** Le planning reste dans germ ; plus rien n'est lu ni écrit dans le Google Sheet. */
    /** Relie un trimestre délié à un autre Google Sheet. */
    public function relier(string $spreadsheetId): void
    {
        $this->spreadsheetId = $spreadsheetId;
    }

    public function delier(): void
    {
        $this->spreadsheetId = null;
    }

    public function getAdresse(): ?string
    {
        return null === $this->spreadsheetId ? null : 'https://docs.google.com/spreadsheets/d/'.$this->spreadsheetId.'/edit';
    }

    /** @return array<string, list<string>> */
    public function getProgrammes(): array
    {
        return $this->programmes;
    }

    public function setProgrammes(array $programmes): void
    {
        $this->programmes = $programmes;
    }

    /** @return list<string> */
    public function getSamedis(): array
    {
        return $this->samedis;
    }

    public function setSamedis(array $samedis): void
    {
        $this->samedis = array_values($samedis);
    }

    public function getDerniereSynchro(): ?\DateTimeImmutable
    {
        return $this->derniereSynchro;
    }

    public function setDerniereSynchro(\DateTimeImmutable $date): void
    {
        $this->derniereSynchro = $date;
    }
}
