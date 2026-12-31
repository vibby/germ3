<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Une personne a demandé, sans être connectée, à recevoir les messages du
 * planning. La demande attend qu'un admin la valide ou la refuse ; elle est
 * effacée dans les deux cas.
 */
#[ORM\Entity]
class DemandeInscription
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** « Prénom Nom », tel que la personne l'a écrit. */
    #[ORM\Column(length: 201)]
    private string $nom;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $prenom = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $nomDeFamille = null;

    #[ORM\Column(length: 180)]
    private string $email;

    #[ORM\Column]
    private \DateTimeImmutable $creeLe;

    /** Langue de la page où la personne a fait sa demande. */
    #[ORM\Column(length: 5, nullable: true)]
    private ?string $langue = null;

    public function __construct(string $prenom, string $nomDeFamille, string $email, \DateTimeImmutable $creeLe, ?string $langue = null)
    {
        $this->langue = $langue;
        $this->prenom = $prenom;
        $this->nomDeFamille = $nomDeFamille;
        $this->nom = trim($prenom.' '.$nomDeFamille);
        $this->email = $email;
        $this->creeLe = $creeLe;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNom(): string
    {
        return $this->nom;
    }

    /** Null pour une demande d'avant les prénoms : seul le nom était demandé. */
    public function getPrenom(): ?string
    {
        return $this->prenom;
    }

    public function getNomDeFamille(): ?string
    {
        return $this->nomDeFamille;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getCreeLe(): \DateTimeImmutable
    {
        return $this->creeLe;
    }

    public function getLangue(): ?string
    {
        return $this->langue;
    }
}
