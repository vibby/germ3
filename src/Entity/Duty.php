<?php

namespace App\Entity;

use App\Planning\Grille\Texte;
use App\Repository\DutyRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un poste d'un événement : une ligne du Sheet (sonorisation, prédication…),
 * tenue chaque semaine par une ou plusieurs personnes du lieu de l'événement.
 */
#[ORM\Entity(repositoryClass: \App\Repository\DutyRepository::class)]
#[ORM\Table(name: 'poste')]
class Duty
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'evenement_id', nullable: false)]
    private \App\Entity\Event $event;

    /** Identifiant stable, qui ne change pas quand on renomme le poste. */
    #[ORM\Column(name: 'cle', length: 60, unique: true)]
    private string $key;

    /** Ce qu'il faut savoir faire ; le poste en prend le nom. */
    #[ORM\ManyToOne(cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'role_id', nullable: false)]
    private Role $role;

    /** Libellé de la ligne en colonne B du Sheet ; « * » à la fin accepte n'importe quelle suite. */
    #[ORM\Column(name: 'libelle_sheet', length: 100)]
    private string $sheetLabel;

    /** Nombre de personnes attendues chaque samedi. */
    #[ORM\Column(name: 'places')]
    private int $places;

    /** Le département qui remplit ce poste ; null : seulement les super admins. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'departement_id', onDelete: 'SET NULL')]
    private ?\App\Entity\Department $department = null;

    /** Ordre d'affichage dans le planning. */
    #[ORM\Column(name: 'ordre')]
    private int $rank;

    /** @param Role|string $role un nom crée un nouveau rôle */
    public function __construct(\App\Entity\Event $evenement, string $cle, Role|string $role, string $libelleSheet, int $places = 1, int $ordre = 0)
    {
        $this->event = $evenement;
        $this->key = $cle;
        $this->update(\is_string($role) ? new Role($role) : $role, $libelleSheet, $places, $ordre);
    }

    public function getRole(): Role
    {
        return $this->role;
    }

    public function getEvent(): \App\Entity\Event
    {
        return $this->event;
    }

    public function move(\App\Entity\Event $evenement): void
    {
        $this->event = $evenement;
    }

    /** La date du poste la semaine d'un samedi du Sheet (Y-m-d). */
    public function dateForSaturday(string $samedi): string
    {
        return $this->event->dateForSaturday($samedi);
    }

    /** Le samedi de la colonne du Sheet pour une date du poste (Y-m-d). */
    public function saturdayOf(string $date): string
    {
        return $this->event->saturdayOf($date);
    }

    public function update(Role $role, string $libelleSheet, int $places, int $ordre): void
    {
        $this->role = $role;
        $this->sheetLabel = $libelleSheet;
        $this->places = $places;
        $this->rank = $ordre;
    }

    public function getDepartment(): ?\App\Entity\Department
    {
        return $this->department;
    }

    public function setDepartment(?\App\Entity\Department $departement): void
    {
        $this->department = $departement;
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

    public function getPlaces(): int
    {
        return $this->places;
    }

    public function getRank(): int
    {
        return $this->rank;
    }

    /** Deux postes de même ligne (du même événement) se partagent chaque case, dans leur ordre d'affichage. */
    public function sharesItsRowWith(self $autre): bool
    {
        return $this->event->sameSectionAs($autre->event)
            && Texte::libelle($this->sheetLabel) === Texte::libelle($autre->sheetLabel);
    }

    /** Reconnaît la ligne du Sheet à son libellé normalisé (Texte::libelle). */
    public function matches(string $libelleNormalise): bool
    {
        return Texte::correspond($this->sheetLabel, $libelleNormalise);
    }
}
