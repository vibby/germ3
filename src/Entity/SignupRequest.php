<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Une personne a demandé, sans être connectée, à recevoir les messages du
 * planning. La demande attend qu'un admin la valide ou la refuse ; elle est
 * effacée dans les deux cas.
 */
#[ORM\Entity]
#[ORM\Table(name: 'demande_inscription')]
class SignupRequest
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** « Prénom Nom », tel que la personne l'a écrit. */
    #[ORM\Column(name: 'nom', length: 201)]
    private string $name;

    #[ORM\Column(name: 'prenom', length: 100, nullable: true)]
    private ?string $firstName = null;

    #[ORM\Column(name: 'nom_de_famille', length: 100, nullable: true)]
    private ?string $lastName = null;

    #[ORM\Column(name: 'email', length: 180)]
    private string $email;

    #[ORM\Column(name: 'cree_le')]
    private \DateTimeImmutable $createdAt;

    /** Langue de la page où la personne a fait sa demande. */
    #[ORM\Column(name: 'langue', length: 5, nullable: true)]
    private ?string $language = null;

    public function __construct(string $firstName, string $lastName, string $email, \DateTimeImmutable $createdAt, ?string $language = null)
    {
        $this->language = $language;
        $this->firstName = $firstName;
        $this->lastName = $lastName;
        $this->name = trim($firstName.' '.$lastName);
        $this->email = $email;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** Null pour une demande d'avant les prénoms : seul le nom était demandé. */
    public function getFirstName(): ?string
    {
        return $this->firstName;
    }

    public function getLastName(): ?string
    {
        return $this->lastName;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }
}
