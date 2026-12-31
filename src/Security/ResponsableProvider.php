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
 * Les personnes du groupe admin, retrouvées par leur e-mail. Une personne qui
 * quitte le groupe, ou dont le mot de passe change, est déconnectée.
 *
 * @implements UserProviderInterface<Responsable>
 */
final class ResponsableProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    public function __construct(
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        return Responsable::de($this->personne($identifier));
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof Responsable) {
            throw new UnsupportedUserException();
        }
        $personne = $this->personne($user->getUserIdentifier());
        if ($personne->getId() !== $user->getId()) {
            throw new UserNotFoundException();
        }
        // Si le mot de passe a changé, Symfony compare les empreintes et déconnecte.
        return Responsable::de($personne);
    }

    public function supportsClass(string $class): bool
    {
        return Responsable::class === $class;
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if ($user instanceof Responsable) {
            $this->personne($user->getUserIdentifier())->setPassword($newHashedPassword);
            $this->em->flush();
        }
    }

    private function personne(string $email): \App\Entity\Person
    {
        $personne = $this->personnes->findOneBy(['email' => mb_strtolower(trim($email))]);
        if (null === $personne || !$personne->canLogIn()) {
            throw new UserNotFoundException();
        }

        return $personne;
    }
}
