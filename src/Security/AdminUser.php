<?php

namespace App\Security;

use App\Entity\Person;
use App\Support\Values;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A logged-in person of the admin group. Distinct from the Person entity,
 * whose "roles" are the schedule's tasks.
 */
final class AdminUser implements UserInterface, PasswordAuthenticatedUserInterface
{
    public function __construct(
        private readonly int $id,
        private readonly string $email,
        private readonly string $name,
        private readonly ?string $password,
        /** null: super admin, the whole tool; otherwise only this department's schedule. */
        private readonly ?int $department = null,
    ) {
    }

    public static function of(Person $person): self
    {
        return new self((int) $person->getId(), (string) $person->getEmail(), $person->getName(), $person->getPassword(), $person->getDepartment()?->getId());
    }

    /**
     * Safeguard: a coordinator does not demote themselves (neither "Demote", nor a department on their record,
     * nor deleting their record, nor an invitation to themselves). Another super admin does it for them.
     */
    public static function isSelf(mixed $user, ?Person $person): bool
    {
        return $user instanceof self && null !== $person && $user->getId() === $person->getId();
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getUserIdentifier(): string
    {
        // A member of the admin group logs in with their e-mail address: it is never empty.
        \assert('' !== $this->email);

        return $this->email;
    }

    /** Shown in the header. */
    public function getName(): string
    {
        return mb_convert_case($this->name, \MB_CASE_TITLE);
    }

    public function getDepartment(): ?int
    {
        return $this->department;
    }

    /** A change of department changes the roles: Symfony then logs the session out. */
    public function getRoles(): array
    {
        return null === $this->department ? ['ROLE_SUPER_ADMIN'] : ['ROLE_ADMIN', 'ROLE_DEPARTEMENT_'.$this->department];
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function eraseCredentials(): void
    {
    }

    /** The password hash does not go into the session. */
    public function __serialize(): array
    {
        return ['id' => $this->id, 'email' => $this->email, 'name' => $this->name, 'motDePasse' => null === $this->password ? null : hash('crc32c', $this->password), 'department' => $this->department];
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        $this->id = Values::int($data, 'id');
        $this->email = Values::string($data, 'email');
        $this->name = Values::string($data, 'name');
        $this->password = Values::nullableString($data, 'motDePasse');
        $this->department = Values::nullableInt($data, 'department');
    }
}
