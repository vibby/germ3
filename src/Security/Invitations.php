<?php

namespace App\Security;

use App\Entity\Invitation;
use App\Entity\Person;
use App\Language\InLanguage;
use App\Repository\AssignmentRepository;
use App\Repository\InvitationRepository;
use App\Repository\PersonRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use App\Language\Refusal;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

use function Symfony\Component\Translation\t;

/**
 * Account creation by invitation: an admin gives an e-mail address, the person
 * receives a link for them alone, valid for 24 hours, and chooses their
 * password. The account created is in the admin group.
 */
final class Invitations
{
    public const LIFETIME = '+24 hours';

    public function __construct(
        private readonly InvitationRepository $invitations,
        private readonly \App\Repository\PersonRepository $people,
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        private readonly Environment $twig,
        private readonly PasswordHasherFactoryInterface $hasher,
        private readonly \App\People\ScheduleName $scheduleName,
        private readonly InLanguage $inLanguage,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /** Why this address cannot be invited, or null. */
    public function refusal(string $email, ?\App\Entity\Person $person): string|TranslatableMessage|null
    {
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return 'This e-mail address is not valid.';
        }
        $holder = $this->people->findOneBy(['email' => $email]);
        if (null !== $holder && null !== $person && $holder !== $person) {
            return t('This e-mail address already belongs to %name%.', ['%name%' => $holder->getFullName()]);
        }
        $record = $person ?? $holder;
        if (null !== $record && $record->canLogIn()) {
            return t('%name% already has an account. If forgotten: “Forgot your password?” on the login page.', ['%name%' => $record->getFullName()]);
        }

        return null;
    }

    /**
     * Sends the link. Earlier invitations to this address no longer work.
     *
     * @throws \InvalidArgumentException                                          address refused
     * @throws \Symfony\Component\Mailer\Exception\TransportExceptionInterface
     */
    public function invite(string $email, ?\App\Entity\Person $person, string $invitedBy, ?\App\Entity\Department $department = null): Invitation
    {
        $email = mb_strtolower(trim($email));
        $person ??= $this->people->findOneBy(['email' => $email]);
        if (null !== $refusal = $this->refusal($email, $person)) {
            throw $refusal instanceof TranslatableMessage ? Refusal::translatable($refusal->getMessage(), $refusal->getParameters()) : new Refusal($refusal);
        }
        $now = $this->clock->now();
        foreach ($this->pending() as $former) {
            if ($former->getEmail() === $email) {
                $former->use($now);
            }
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $invitation = new Invitation($email, $person, $invitedBy, self::fingerprint($token), $now, $now->modify(self::LIFETIME));
        $invitation->setDepartment($department);
        $this->em->persist($invitation);
        $this->em->flush();

        // In the invited person's language, not in the coordinator's.
        $language = InLanguage::of($person);
        $variables = [
            'first_name' => null === $person ? null : $person->getFirstName(),
            'invited_by' => $invitedBy,
            'link' => $this->urls->generate('invitation', ['_locale' => $language, 'token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
            'language' => $language,
        ];
        $this->mailer->send($this->inLanguage->run($language, fn () => (new Email())
            ->to($email)
            ->subject($this->translator->trans('germ: create your account'))
            ->text($this->twig->render('invitation/email.txt.twig', $variables))
            ->html($this->twig->render('invitation/email.html.twig', $variables))));

        return $invitation;
    }

    /** @return list<Invitation> invitations still valid, most recent first */
    public function pending(): array
    {
        $now = $this->clock->now();

        return array_values(array_filter(
            $this->invitations->findBy(['usedAt' => null], ['createdAt' => 'DESC']),
            fn (Invitation $i) => $i->isValid($now),
        ));
    }

    /** A person's invitations that are still valid. @return list<Invitation> */
    public function pendingFor(\App\Entity\Person $person): array
    {
        return array_values(array_filter($this->pending(), fn (Invitation $i) => $i->getPerson()?->getId() === $person->getId()));
    }

    public function cancel(Invitation $invitation): void
    {
        $invitation->use($this->clock->now());
        $this->em->flush();
    }

    public function find(string $token): ?Invitation
    {
        $match = $this->invitations->findOneBy(['fingerprint' => self::fingerprint($token)]);

        return null !== $match && $match->isValid($this->clock->now()) ? $match : null;
    }

    /** Why the account cannot be created with this name, or null. */
    public function nameRefusal(Invitation $invitation, string $firstName, string $lastName): string|TranslatableMessage|null
    {
        if (true === $invitation->getPerson()?->isIdentified()) {
            return null;
        }

        return match (true) {
            '' === trim($firstName) => 'Enter your first name. (formal)',
            '' === trim($lastName) => 'Enter your last name. (formal)',
            mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100 => 'First name and last name are at most 100 characters each.',
            null !== $invitation->getPerson() => null,
            default => $this->people->nameRefusalFor($this->scheduleName->for($firstName, $lastName)),
        };
    }

    /** Creates the account (or completes the planned record); the link no longer works. */
    public function accept(Invitation $invitation, string $firstName, string $lastName, string $password, ?string $language = null): \App\Entity\Person
    {
        $person = $invitation->getPerson() ?? $this->people->findOneBy(['email' => $invitation->getEmail()]);
        if (null === $person) {
            $person = new \App\Entity\Person($this->scheduleName->for($firstName, $lastName));
            $this->em->persist($person);
            foreach ($this->assignments->findBy(['person' => null, 'note' => false]) as $assignment) {
                if ($person->answersTo($assignment->getNameInSheet())) {
                    $assignment->recognize($person);
                }
            }
        }
        if (!$person->isIdentified() && '' !== trim($firstName) && '' !== trim($lastName)) {
            $person->identify($firstName, $lastName);
        }
        $person->setEmail($invitation->getEmail());
        $person->setAdmin(true);
        $person->setLanguage($language ?? $person->getLanguage());
        $person->setDepartment($invitation->getDepartment());
        $person->setPassword($this->hasher->getPasswordHasher(AdminUser::class)->hash($password));
        $invitation->use($this->clock->now());
        $this->em->flush();

        return $person;
    }

    /** Invitations expired more than a day ago. @return int rows deleted */
    public function deleteOld(): int
    {
        return $this->em->createQueryBuilder()
            ->delete(Invitation::class, 'i')
            ->where('i.expiresAt < :limite')
            ->setParameter('limite', $this->clock->now()->modify('-1 day'), Types::DATETIME_IMMUTABLE)
            ->getQuery()->execute();
    }

    private static function fingerprint(string $token): string
    {
        return hash('sha256', $token);
    }
}
