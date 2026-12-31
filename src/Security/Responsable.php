<?php

namespace App\Security;

use App\Entity\Person;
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
        /** null : super admin, tout l'outil ; sinon seulement le planning de ce département. */
        private readonly ?int $departement = null,
    ) {
    }

    public static function de(\App\Entity\Person $personne): self
    {
        return new self((int) $personne->getId(), (string) $personne->getEmail(), $personne->getName(), $personne->getPassword(), $personne->getDepartment()?->getId());
    }

    /**
     * Garde-fou : un responsable ne se déclasse pas lui-même (ni « Déclasser », ni département sur sa fiche,
     * ni suppression de sa fiche, ni invitation à soi-même). Un autre super admin le fait pour lui.
     */
    public static function estSoiMeme(mixed $utilisateur, ?\App\Entity\Person $personne): bool
    {
        return $utilisateur instanceof self && null !== $personne && $utilisateur->getId() === $personne->getId();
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

    public function getDepartement(): ?int
    {
        return $this->departement;
    }

    /** Un changement de département change les rôles : Symfony déconnecte alors la session. */
    public function getRoles(): array
    {
        return null === $this->departement ? ['ROLE_SUPER_ADMIN'] : ['ROLE_ADMIN', 'ROLE_DEPARTEMENT_'.$this->departement];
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
        return ['id' => $this->id, 'email' => $this->email, 'nom' => $this->nom, 'motDePasse' => null === $this->motDePasse ? null : hash('crc32c', $this->motDePasse), 'departement' => $this->departement];
    }

    public function __unserialize(array $donnees): void
    {
        [$this->id, $this->email, $this->nom, $this->motDePasse, $this->departement] = [$donnees['id'], $donnees['email'], $donnees['nom'], $donnees['motDePasse'], $donnees['departement'] ?? null];
    }
}
