<?php

namespace App\Messaging;

use App\Entity\Assignment;
use App\Entity\PersonalLink;
use App\Entity\ReceivedMessage;
use App\Entity\Person;
use App\Messaging\Templates\Templates;
use App\Planning\Status;
use App\Whatsapp\Replies;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The bot cannot answer written messages. To whoever writes to it, it sends
 * two personal links: their settings (channel, phone) and their next
 * services, where the person can say they are unavailable.
 */
final class PersonalSpace
{
    public const LIFETIME = '+30 days';
    public const CHANNEL_PAGE = 'web';

    public const TEXT = 'Je suis Onésime, l’assistant du planning : je ne sais pas répondre aux messages écrits. Ton message est gardé pour les responsables du planning.';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly UrlGeneratorInterface $urls,
        private readonly Replies $replies,
        private readonly RateLimiterFactory $reponseAuxMessagesLimiter,
        private readonly Templates $templates,
        private readonly PersonalLinks $links,
        private readonly Outgoing $outgoing,
    ) {
    }

    /**
     * The answer to a written message, or null if it was already given
     * recently (a person who writes three messages receives only one).
     *
     * @return array{text: string, links: list<array{text: string, address: string}>}|null
     */
    public function response(\App\Entity\Person $person): ?array
    {
        if (null === $person->getId() || !$this->reponseAuxMessagesLimiter->create('personne_'.$person->getId())->consume()->isAccepted()) {
            return null;
        }
        return ['text' => $this->templates->text('reponse_libre', \App\Language\InLanguage::of($person)), 'links' => $this->links->create($person)];
    }

    /** For WhatsApp, where the links are in the text. */
    public static function asText(array $response): string
    {
        $rows = [$response['text'], ''];
        foreach ($response['links'] as $link) {
            $rows[] = $link['text'].' : '.$link['address'];
        }

        return implode("\n", $rows);
    }

    public function find(string $token): ?\App\Entity\PersonalLink
    {
        $link = '' === $token ? null : $this->em->getRepository(\App\Entity\PersonalLink::class)->findOneBy(['fingerprint' => hash('sha256', $token)]);

        return null !== $link && $link->isValid($this->clock->now()) ? $link : null;
    }

    /** @return list<\App\Entity\Assignment> from today on, in order */
    public function upcomingServices(\App\Entity\Person $person): array
    {
        return $this->em->createQueryBuilder()
            ->select('a', 'p')
            ->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')
            ->where('a.person = :person')
            ->andWhere('a.date >= :today')
            ->setParameter('person', $person)
            ->setParameter('today', $this->today(), Types::DATE_IMMUTABLE)
            ->orderBy('a.date', 'ASC')
            ->addOrderBy('a.position', 'ASC')
            ->getQuery()->getResult();
    }

    /** @return string what is shown to the person */
    public function declareUnavailable(\App\Entity\Person $person, \App\Entity\Assignment $slot): string
    {
        if ($slot->getPerson() !== $person || $slot->getDate() < $this->today()) {
            return $this->outgoing->to($person, 'This service is no longer yours.');
        }
        if (Status::Refused === $slot->getStatus()) {
            return $this->outgoing->to($person, 'It was already noted.');
        }
        $received = \App\Entity\ReceivedMessage::buttonReply(self::CHANNEL_PAGE, $person, sprintf('Indisponible pour %s', mb_strtolower($slot->getDuty()->getLabel())), $this->clock->now());
        $received->understand(Status::Refused, $slot->getDate());
        $this->em->persist($received);
        $this->replies->apply([$slot], Status::Refused);
        $this->em->flush();

        return $this->outgoing->to($person, 'Noted: your place is free again, and your coordinator has been told. Thank you for letting us know.');
    }

    public function deleteOld(): int
    {
        return $this->em->createQueryBuilder()
            ->delete(\App\Entity\PersonalLink::class, 'l')
            ->where('l.expiresAt < :now')
            ->setParameter('now', $this->clock->now(), Types::DATETIME_IMMUTABLE)
            ->getQuery()->execute();
    }

    private function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
    }
}
