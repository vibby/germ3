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

    /** Tel que la personne l'a écrit. */
    #[ORM\Column(length: 100)]
    private string $nom;

    #[ORM\Column(length: 180)]
    private string $email;

    #[ORM\Column]
    private \DateTimeImmutable $creeLe;

    public function __construct(string $nom, string $email, \DateTimeImmutable $creeLe)
    {
        $this->nom = $nom;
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

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getCreeLe(): \DateTimeImmutable
    {
        return $this->creeLe;
    }
}
