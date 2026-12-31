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
    public function response(\App\Entity\Person $personne): ?array
    {
        if (null === $personne->getId() || !$this->reponseAuxMessagesLimiter->create('personne_'.$personne->getId())->consume()->isAccepted()) {
            return null;
        }
        return ['texte' => $this->templates->text('reponse_libre'), 'liens' => $this->links->create($personne)];
    }

    /** Pour WhatsApp, où les liens sont dans le texte. */
    public static function asText(array $reponse): string
    {
        $lignes = [$reponse['texte'], ''];
        foreach ($reponse['liens'] as $lien) {
            $lignes[] = $lien['texte'].' : '.$lien['adresse'];
        }

        return implode("\n", $lignes);
    }

    public function find(string $jeton): ?\App\Entity\PersonalLink
    {
        $lien = '' === $jeton ? null : $this->em->getRepository(\App\Entity\PersonalLink::class)->findOneBy(['fingerprint' => hash('sha256', $jeton)]);

        return null !== $lien && $lien->isValid($this->clock->now()) ? $lien : null;
    }

    /** @return list<\App\Entity\Assignment> à partir d'aujourd'hui, dans l'ordre */
    public function upcomingServices(\App\Entity\Person $personne): array
    {
        return $this->em->createQueryBuilder()
            ->select('a', 'p')
            ->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')
            ->where('a.person = :personne')
            ->andWhere('a.date >= :aujourdhui')
            ->setParameter('personne', $personne)
            ->setParameter('aujourdhui', $this->today(), Types::DATE_IMMUTABLE)
            ->orderBy('a.date', 'ASC')
            ->addOrderBy('a.position', 'ASC')
            ->getQuery()->getResult();
    }

    /** @return string ce qui est montré à la personne */
    public function declareUnavailable(\App\Entity\Person $personne, \App\Entity\Assignment $place): string
    {
        if ($place->getPerson() !== $personne || $place->getDate() < $this->today()) {
            return 'Ce service n’est plus le tien.';
        }
        if (Status::Refused === $place->getStatus()) {
            return 'C’était déjà noté.';
        }
        $recu = \App\Entity\ReceivedMessage::buttonReply(self::CHANNEL_PAGE, $personne, sprintf('Indisponible pour %s', mb_strtolower($place->getDuty()->getLabel())), $this->clock->now());
        $recu->understand(Status::Refused, $place->getDate());
        $this->em->persist($recu);
        $this->replies->apply([$place], Status::Refused);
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
