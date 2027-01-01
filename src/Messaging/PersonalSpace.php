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
 * Le bot ne sait pas répondre aux messages écrits. À qui lui écrit, il envoie
 * deux liens personnels : ses réglages (canal, téléphone) et ses prochains
 * services, où la personne peut se dire indisponible.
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
    ) {
    }

    /**
     * La réponse à un message écrit, ou null si elle a déjà été faite depuis
     * peu (une personne qui écrit trois messages n'en reçoit qu'une).
     *
     * @return array{texte: string, liens: list<array{texte: string, adresse: string}>}|null
     */
    public function response(\App\Entity\Person $person): ?array
    {
        if (null === $person->getId() || !$this->reponseAuxMessagesLimiter->create('personne_'.$person->getId())->consume()->isAccepted()) {
            return null;
        }
        return ['texte' => $this->templates->text('reponse_libre'), 'liens' => $this->links->create($person)];
    }

    /** Pour WhatsApp, où les liens sont dans le texte. */
    public static function asText(array $response): string
    {
        $rows = [$response['texte'], ''];
        foreach ($response['liens'] as $link) {
            $rows[] = $link['texte'].' : '.$link['adresse'];
        }

        return implode("\n", $rows);
    }

    public function find(string $token): ?\App\Entity\PersonalLink
    {
        $link = '' === $token ? null : $this->em->getRepository(\App\Entity\PersonalLink::class)->findOneBy(['fingerprint' => hash('sha256', $token)]);

        return null !== $link && $link->isValid($this->clock->now()) ? $link : null;
    }

    /** @return list<\App\Entity\Assignment> à partir d'aujourd'hui, dans l'ordre */
    public function upcomingServices(\App\Entity\Person $person): array
    {
        return $this->em->createQueryBuilder()
            ->select('a', 'p')
            ->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')
            ->where('a.person = :personne')
            ->andWhere('a.date >= :aujourdhui')
            ->setParameter('personne', $person)
            ->setParameter('aujourdhui', $this->today(), Types::DATE_IMMUTABLE)
            ->orderBy('a.date', 'ASC')
            ->addOrderBy('a.position', 'ASC')
            ->getQuery()->getResult();
    }

    /** @return string ce qui est montré à la personne */
    public function declareUnavailable(\App\Entity\Person $person, \App\Entity\Assignment $slot): string
    {
        if ($slot->getPerson() !== $person || $slot->getDate() < $this->today()) {
            return 'Ce service n’est plus le tien.';
        }
        if (Status::Refused === $slot->getStatus()) {
            return 'C’était déjà noté.';
        }
        $received = \App\Entity\ReceivedMessage::buttonReply(self::CHANNEL_PAGE, $person, sprintf('Indisponible pour %s', mb_strtolower($slot->getDuty()->getLabel())), $this->clock->now());
        $received->understand(Status::Refused, $slot->getDate());
        $this->em->persist($received);
        $this->replies->apply([$slot], Status::Refused);
        $this->em->flush();

        return 'C’est noté : ta place est libérée, et ton responsable est prévenu. Merci d’avoir prévenu.';
    }

    public function deleteOld(): int
    {
        return $this->em->createQueryBuilder()
            ->delete(\App\Entity\PersonalLink::class, 'l')
            ->where('l.expiresAt < :maintenant')
            ->setParameter('maintenant', $this->clock->now(), Types::DATETIME_IMMUTABLE)
            ->getQuery()->execute();
    }

    private function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
    }
}
