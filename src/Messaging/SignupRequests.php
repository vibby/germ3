<?php

namespace App\Messaging;

use App\Entity\SignupRequest;
use App\Entity\Person;
use App\Language\Refusal;
use App\Planning\Grid\Text;
use App\Repository\PersonRepository;
use App\Whatsapp\SendRefused;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

use function Symfony\Component\Translation\t;

/**
 * Inscription libre : la personne donne son nom et son e-mail, un admin
 * valide, puis elle reçoit l'invitation à choisir ses messages (Inscriptions).
 */
final class SignupRequests
{
    /** Une demande que personne n'a traitée est effacée au bout de ce délai. */
    public const LIFETIME = '-90 days';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly \App\Repository\PersonRepository $people,
        private readonly Signups $signups,
        private readonly ClockInterface $clock,
        private readonly \App\People\ScheduleName $scheduleName,
    ) {
    }

    /** Pourquoi la saisie n'est pas acceptable, ou null. Ne dit jamais si l'adresse est connue. */
    public function refusal(string $firstName, string $lastName, string $email): ?string
    {
        return match (true) {
            '' === Text::name($firstName) => 'Enter your first name.',
            '' === Text::name($lastName) => 'Enter your last name.',
            mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100 => 'Your first name and last name cannot exceed 100 characters each.',
            mb_strlen($email) > 180 || false === filter_var($email, \FILTER_VALIDATE_EMAIL) => 'This e-mail address is not valid.',
            default => null,
        };
    }

    /** Enregistre la demande ; une adresse déjà connue, ou déjà en attente, n'en crée pas une deuxième. */
    public function request(string $firstName, string $lastName, string $email, ?string $language = null): void
    {
        $email = mb_strtolower(trim($email));
        if (null !== $this->people->findOneBy(['email' => $email]) || null !== $this->repository()->findOneBy(['email' => $email])) {
            return;
        }
        $own = static fn (string $t) => trim((string) preg_replace('/\s+/u', ' ', $t));
        $this->em->persist(new \App\Entity\SignupRequest($own($firstName), $own($lastName), $email, $this->clock->now(), $language));
        $this->em->flush();
    }

    /** @return list<\App\Entity\SignupRequest> les plus anciennes d'abord */
    public function pending(): array
    {
        return $this->repository()->findBy([], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }

    /** La fiche qui a sans doute ce nom, pour la proposer à l'admin. */
    public function likelyPerson(\App\Entity\SignupRequest $request): ?\App\Entity\Person
    {
        $firstName = $request->getFirstName();
        $family = (string) $request->getLastName();
        // Le nom du planning est souvent le prénom, ou le prénom et l'initiale.
        $names = null === $firstName ? [$request->getName()] : [$request->getName(), $firstName.' '.mb_substr($family, 0, 1).'.', $firstName];
        foreach ($names as $name) {
            foreach ($this->people->findAll() as $person) {
                if ($person->answersTo($name)) {
                    return $person;
                }
            }
        }

        return $this->people->nearest($firstName ?? $request->getName());
    }

    /**
     * Rattache l'adresse à une fiche existante, ou crée la fiche, puis envoie
     * l'invitation à choisir ses messages. La demande est effacée.
     *
     * @return \App\Entity\Person la fiche
     *
     * @throws \InvalidArgumentException nom ou adresse refusés ; rien n'est changé
     * @throws SendRefused                l'e-mail n'est pas parti ; la fiche est enregistrée
     */
    public function approve(\App\Entity\SignupRequest $request, ?\App\Entity\Person $record, string $invitedBy): \App\Entity\Person
    {
        $holder = $this->people->findOneBy(['email' => $request->getEmail()]);
        if (null !== $holder && $holder !== $record) {
            throw Refusal::translatable('The address %email% already belongs to %name%.', ['%email%' => $request->getEmail(), '%name%' => $holder->getFullName()]);
        }
        if (null === $record) {
            $name = null === $request->getFirstName() ? $request->getName() : $this->scheduleName->for($request->getFirstName(), (string) $request->getLastName());
            if (null !== $refusal = $this->people->nameRefusalFor($name)) {
                throw Refusal::translatable('%refusal% Choose the existing record, or create the person by hand.', ['%refusal%' => \is_string($refusal) ? t($refusal) : $refusal]);
            }
            $record = new \App\Entity\Person($name);
            $this->em->persist($record);
        } elseif (null !== $record->getEmail() && $record->getEmail() !== $request->getEmail()) {
            throw Refusal::translatable('%name% already has another e-mail address (%email%): change it in their record if it is really them.', ['%name%' => $record->getFullName(), '%email%' => $record->getEmail()]);
        }
        $record->setEmail($request->getEmail());
        if (null === $record->getLanguage()) {
            $record->setLanguage($request->getLanguage());
        }
        // Une fiche déjà complétée garde le prénom et le nom choisis par les responsables.
        if (null !== $request->getFirstName() && !$record->isIdentified()) {
            $record->identify($request->getFirstName(), (string) $request->getLastName());
        }
        $this->em->remove($request);
        $this->em->flush();
        $this->signups->invite($record, $invitedBy);

        return $record;
    }

    public function reject(\App\Entity\SignupRequest $request): void
    {
        $this->em->remove($request);
        $this->em->flush();
    }

    public function deleteOld(): int
    {
        return $this->em->createQueryBuilder()
            ->delete(\App\Entity\SignupRequest::class, 'd')
            ->where('d.createdAt < :limite')
            ->setParameter('limite', $this->clock->now()->modify(self::LIFETIME), Types::DATETIME_IMMUTABLE)
            ->getQuery()->execute();
    }

    /** @return \Doctrine\ORM\EntityRepository<\App\Entity\SignupRequest> */
    private function repository(): \Doctrine\ORM\EntityRepository
    {
        return $this->em->getRepository(\App\Entity\SignupRequest::class);
    }
}
