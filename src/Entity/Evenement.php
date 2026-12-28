<?php

namespace App\Entity;

use App\Planning\Grille\Texte;
use App\Repository\EvenementRepository;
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
#[ORM\Entity(repositoryClass: EvenementRepository::class)]
class Evenement
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $libelle;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Lieu $lieu;

    /** Jours après le samedi : 0 le samedi, 1 le dimanche, 4 le mercredi. */
    #[ORM\Column]
    private int $decalage;

    /** « 19:30 », ou null si l'heure n'est pas fixée. */
    #[ORM\Column(length: 5, nullable: true)]
    private ?string $heure;

    #[ORM\Column]
    private int $ordre;

    /** Libellé de la ligne qui ouvre sa section du Sheet (« EN SEMAINE », « MERCREDI* ») ; null : le haut du Sheet. */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $section;

    public function __construct(string $libelle, Lieu $lieu, int $decalage = 0, ?string $heure = null, int $ordre = 0, ?string $section = null)
    {
        $this->modifier($libelle, $lieu, $decalage, $heure, $ordre, $section);
    }

    public function modifier(string $libelle, Lieu $lieu, int $decalage, ?string $heure, int $ordre, ?string $section = null): void
    {
        $this->section = null === $section || '' === trim($section) ? null : trim($section);
        $this->libelle = $libelle;
        $this->lieu = $lieu;
        $this->decalage = $decalage;
        $this->heure = '' === $heure ? null : $heure;
        $this->ordre = $ordre;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLibelle(): string
    {
        return $this->libelle;
    }

    public function getLieu(): Lieu
    {
        return $this->lieu;
    }

    public function getDecalage(): int
    {
        return $this->decalage;
    }

    public function getHeure(): ?string
    {
        return $this->heure;
    }

    public function getOrdre(): int
    {
        return $this->ordre;
    }

    public function getSection(): ?string
    {
        return $this->section;
    }

    public function ouvreSaSection(string $libelleNormalise): bool
    {
        return null !== $this->section && Texte::correspond($this->section, $libelleNormalise);
    }

    public function memeSectionQue(self $autre): bool
    {
        return Texte::libelle($this->section ?? '') === Texte::libelle($autre->section ?? '');
    }

    /** La date de l'événement la semaine d'un samedi (Y-m-d). */
    public function dateDuSamedi(string $samedi): string
    {
        return 0 === $this->decalage ? $samedi : (new \DateTimeImmutable($samedi))->modify(sprintf('+%d days', $this->decalage))->format('Y-m-d');
    }

    /** Le samedi de la colonne du Sheet pour une date de l'événement (Y-m-d). */
    public function samediDe(string $date): string
    {
        return 0 === $this->decalage ? $date : (new \DateTimeImmutable($date))->modify(sprintf('-%d days', $this->decalage))->format('Y-m-d');
    }
}
