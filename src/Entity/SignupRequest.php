<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A person asked, without being logged in, to receive the schedule's
 * messages. The request waits for an admin to approve or refuse it; it is
 * deleted in both cases.
 */
#[ORM\Entity]
#[ORM\Table(name: 'signup_request')]
class SignupRequest
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** "First name Surname", as the person wrote it. */
    #[ORM\Column(name: 'name', length: 201)]
    private string $name;

    #[ORM\Column(name: 'first_name', length: 100, nullable: true)]
    private ?string $firstName = null;

    #[ORM\Column(name: 'last_name', length: 100, nullable: true)]
    private ?string $lastName = null;

    #[ORM\Column(name: 'email', length: 180)]
    private string $email;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    /** Language of the page where the person made their request. */
    #[ORM\Column(name: 'language', length: 5, nullable: true)]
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

    /** Null for a request from before first names: only the name was asked for. */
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
