<?php

namespace App\Security;

use App\Entity\Personne;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Une personne du groupe admin, connectée. Distincte de l'entité Personne,
 * dont les « rôles » sont les tâches du planning.
 */
final class Responsable implements UserInterface, PasswordAuthenticatedUserInterface
{
    public function __construct(
        private readonly int $id,
        private readonly string $email,
        private readonly string $nom,
        private readonly ?string $motDePasse,
    ) {
    }

    public static function de(Personne $personne): self
    {
        return new self((int) $personne->getId(), (string) $personne->getEmail(), $personne->getNom(), $personne->getMotDePasse());
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /** Affiché dans l'en-tête. */
    public function getNom(): string
    {
        return mb_convert_case($this->nom, \MB_CASE_TITLE);
    }

    public function getRoles(): array
    {
        return ['ROLE_ADMIN'];
    }

    public function getPassword(): ?string
    {
        return $this->motDePasse;
    }

    public function eraseCredentials(): void
    {
    }

    /** L'empreinte ne va pas dans la session. */
    public function __serialize(): array
    {
        return ['id' => $this->id, 'email' => $this->email, 'nom' => $this->nom, 'motDePasse' => null === $this->motDePasse ? null : hash('crc32c', $this->motDePasse)];
    }

    public function __unserialize(array $donnees): void
    {
        [$this->id, $this->email, $this->nom, $this->motDePasse] = [$donnees['id'], $donnees['email'], $donnees['nom'], $donnees['motDePasse']];
    }
}
