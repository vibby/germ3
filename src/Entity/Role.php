<?php

namespace App\Entity;

use App\Planning\Grille\Texte;
use App\Repository\RoleRepository;
use Doctrine\ORM\Mapping as ORM;

/** Une tâche du culte : une ligne du Sheet, tenue chaque samedi par une ou plusieurs personnes. */
#[ORM\Entity(repositoryClass: RoleRepository::class)]
class Role
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Identifiant stable, qui ne change pas quand on renomme le rôle. */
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

    public function __construct(string $cle, string $libelle, string $libelleSheet, int $places = 1, int $ordre = 0)
    {
        $this->cle = $cle;
        $this->modifier($libelle, $libelleSheet, $places, $ordre);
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

    /** Deux rôles de même ligne se partagent chaque case, dans leur ordre d'affichage. */
    public function partageSaLigneAvec(self $autre): bool
    {
        return Texte::libelle($this->libelleSheet) === Texte::libelle($autre->libelleSheet);
    }

    /** Reconnaît la ligne du Sheet à son libellé normalisé (Texte::libelle). */
    public function correspondA(string $libelleNormalise): bool
    {
        $attendu = Texte::libelle(rtrim($this->libelleSheet, '* '));

        return str_ends_with(trim($this->libelleSheet), '*')
            ? str_starts_with($libelleNormalise, $attendu)
            : $libelleNormalise === $attendu;
    }
}
