<?php

namespace App\Entity;

use App\Planning\Grille\Texte;
use App\Repository\EventRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un rendez-vous de chaque semaine dans un lieu : culte du samedi matin,
 * samedi après-midi, dimanche, mercredi soir… Ses postes sont des lignes du
 * Google Sheet du trimestre, dont les colonnes sont les samedis : l'événement
 * a lieu « décalage » jours après le samedi de sa colonne.
 *
 * Ses lignes sont cherchées dans sa section du Sheet : celle qui s'ouvre sur
 * la ligne dont le libellé (colonne B) correspond à « section », jusqu'à la
 * section suivante. Sans section, l'événement est lu dans le haut du Sheet,
 * avec le culte du samedi matin.
 */
#[ORM\Entity(repositoryClass: \App\Repository\EventRepository::class)]
#[ORM\Table(name: 'evenement')]
class Event
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'libelle', length: 100)]
    private string $label;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'lieu_id', nullable: false)]
    private \App\Entity\Venue $venue;

    /** Jours après le samedi : 0 le samedi, 1 le dimanche, 4 le mercredi. */
    #[ORM\Column(name: 'decalage')]
    private int $dayOffset;

    /** « 19:30 », ou null si l'heure n'est pas fixée. */
    #[ORM\Column(name: 'heure', length: 5, nullable: true)]
    private ?string $time;

    #[ORM\Column(name: 'ordre')]
    private int $rank;

    /** Libellé de la ligne qui ouvre sa section du Sheet (« EN SEMAINE », « MERCREDI* ») ; null : le haut du Sheet. */
    #[ORM\Column(name: 'section', length: 100, nullable: true)]
    private ?string $section;

    public function __construct(string $libelle, \App\Entity\Venue $lieu, int $decalage = 0, ?string $heure = null, int $ordre = 0, ?string $section = null)
    {
        $this->update($libelle, $lieu, $decalage, $heure, $ordre, $section);
    }

    public function update(string $libelle, \App\Entity\Venue $lieu, int $decalage, ?string $heure, int $ordre, ?string $section = null): void
    {
        $this->section = null === $section || '' === trim($section) ? null : trim($section);
        $this->label = $libelle;
        $this->venue = $lieu;
        $this->dayOffset = $decalage;
        $this->time = '' === $heure ? null : $heure;
        $this->rank = $ordre;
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

    public function opensItsSection(string $libelleNormalise): bool
    {
        return null !== $this->section && Texte::correspond($this->section, $libelleNormalise);
    }

    public function sameSectionAs(self $autre): bool
    {
        return Texte::libelle($this->section ?? '') === Texte::libelle($autre->section ?? '');
    }

    /** La date de l'événement la semaine d'un samedi (Y-m-d). */
    public function dateForSaturday(string $samedi): string
    {
        return 0 === $this->dayOffset ? $samedi : (new \DateTimeImmutable($samedi))->modify(sprintf('+%d days', $this->dayOffset))->format('Y-m-d');
    }

    /** Le samedi de la colonne du Sheet pour une date de l'événement (Y-m-d). */
    public function saturdayOf(string $date): string
    {
        return 0 === $this->dayOffset ? $date : (new \DateTimeImmutable($date))->modify(sprintf('-%d days', $this->dayOffset))->format('Y-m-d');
    }
}
