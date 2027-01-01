<?php

namespace App\Security;

use App\Entity\Person;
use App\Repository\PersonRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * The people of the admin group, found by their e-mail. A person who leaves
 * the group, or whose password changes, is logged out.
 *
 * @implements UserProviderInterface<AdminUser>
 */
final class AdminUserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    public function __construct(
        private readonly \App\Repository\PersonRepository $people,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        return AdminUser::of($this->person($identifier));
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof AdminUser) {
            throw new UnsupportedUserException();
        }
        $person = $this->person($user->getUserIdentifier());
        if ($person->getId() !== $user->getId()) {
            throw new UserNotFoundException();
        }
        // If the password has changed, Symfony compares the hashes and logs out.
        return AdminUser::of($person);
    }

    public function supportsClass(string $class): bool
    {
        return AdminUser::class === $class;
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if ($user instanceof AdminUser) {
            $this->person($user->getUserIdentifier())->setPassword($newHashedPassword);
            $this->em->flush();
        }
    }

    private function person(string $email): \App\Entity\Person
    {
        $person = $this->people->findOneBy(['email' => mb_strtolower(trim($email))]);
        if (null === $person || !$person->canLogIn()) {
            throw new UserNotFoundException();
        }

        return $person;
    }
}
