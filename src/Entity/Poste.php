<?php

namespace App\Entity;

use App\Planning\Grille\Texte;
use App\Repository\PosteRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un poste d'un événement : une ligne du Sheet (sonorisation, prédication…),
 * tenue chaque semaine par une ou plusieurs personnes du lieu de l'événement.
 */
#[ORM\Entity(repositoryClass: PosteRepository::class)]
class Poste
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Evenement $evenement;

    /** Identifiant stable, qui ne change pas quand on renomme le poste. */
    #[ORM\Column(length: 60, unique: true)]
    private string $cle;

    #[ORM\Column(length: 100)]
    private string $libelle;

    /** Libellé de la ligne en colonne B du Sheet ; « * » à la fin accepte n'importe quelle suite. */
    #[ORM\Column(length: 100)]
    private string $libelleSheet;

    /** Nombre de personnes attendues chaque samedi. */
    #[ORM\Column]
    private int $places;

    /** Ordre d'affichage dans le planning. */
    #[ORM\Column]
    private int $ordre;

    public function __construct(Evenement $evenement, string $cle, string $libelle, string $libelleSheet, int $places = 1, int $ordre = 0)
    {
        $this->evenement = $evenement;
        $this->cle = $cle;
        $this->modifier($libelle, $libelleSheet, $places, $ordre);
    }

    public function getEvenement(): Evenement
    {
        return $this->evenement;
    }

    public function deplacer(Evenement $evenement): void
    {
        $this->evenement = $evenement;
    }

    /** La date du poste la semaine d'un samedi du Sheet (Y-m-d). */
    public function dateDuSamedi(string $samedi): string
    {
        return $this->evenement->dateDuSamedi($samedi);
    }

    /** Le samedi de la colonne du Sheet pour une date du poste (Y-m-d). */
    public function samediDe(string $date): string
    {
        return $this->evenement->samediDe($date);
    }

    public function modifier(string $libelle, string $libelleSheet, int $places, int $ordre): void
    {
        $this->libelle = $libelle;
        $this->libelleSheet = $libelleSheet;
        $this->places = $places;
        $this->ordre = $ordre;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCle(): string
    {
        return $this->cle;
    }

    public function getLibelle(): string
    {
        return $this->libelle;
    }

    public function getLibelleSheet(): string
    {
        return $this->libelleSheet;
    }

    public function getPlaces(): int
    {
        return $this->places;
    }

    public function getOrdre(): int
    {
        return $this->ordre;
    }

    /** Deux postes de même ligne (du même événement) se partagent chaque case, dans leur ordre d'affichage. */
    public function partageSaLigneAvec(self $autre): bool
    {
        return $this->evenement->memeSectionQue($autre->evenement)
            && Texte::libelle($this->libelleSheet) === Texte::libelle($autre->libelleSheet);
    }

    /** Reconnaît la ligne du Sheet à son libellé normalisé (Texte::libelle). */
    public function correspondA(string $libelleNormalise): bool
    {
        return Texte::correspond($this->libelleSheet, $libelleNormalise);
    }
}
