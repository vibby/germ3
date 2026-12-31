<?php

namespace App\Messaging;

use App\Entity\ReceivedMessage;
use App\Entity\Person;
use App\Entity\AvailabilityResponse;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterPeriod;
use App\Repository\ReceivedMessageRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ce qu'une personne a transmis, du plus récent au plus ancien : ses messages
 * WhatsApp et Telegram, ses réponses par les boutons (e-mail, Telegram) et
 * ses réponses aux disponibilités sur le site.
 */
final class History
{
    public const MAX = 10;

    public function __construct(
        private readonly \App\Repository\ReceivedMessageRepository $received,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return list<array{le: \DateTimeImmutable, par: string, texte: string, reponse: ?Status, jour: ?\DateTimeImmutable}>
     */
    public function latest(\App\Entity\Person $personne): array
    {
        $lignes = [];
        foreach ($this->received->findBy(['person' => $personne], ['sentAt' => 'DESC', 'id' => 'DESC'], self::MAX) as $m) {
            $lignes[] = [
                'le' => $m->getSentAt(),
                'par' => self::by($m),
                'texte' => $m->getText(),
                'reponse' => $m->getReply(),
                'jour' => $m->getDay(),
            ];
        }
        $reponses = $this->em->getRepository(\App\Entity\AvailabilityResponse::class)->findBy(['person' => $personne], ['answeredAt' => 'DESC'], self::MAX);
        foreach ($reponses as $r) {
            $lignes[] = ['le' => $r->getAnsweredAt(), 'par' => 'availability page', 'texte' => self::availabilities($r), 'reponse' => null, 'jour' => null];
        }
        usort($lignes, fn (array $a, array $b) => $b['le'] <=> $a['le']);

        return \array_slice($lignes, 0, self::MAX);
    }

    private static function by(\App\Entity\ReceivedMessage $m): string
    {
        $bouton = '' === $m->getProfileName() && str_contains($m->getExternalId(), ':reponse:');

        return match ($m->getChannel()) {
            \App\Entity\Person::CHANNEL_EMAIL => 'link in an e-mail',
            \App\Entity\Person::CHANNEL_TELEGRAM => $bouton ? 'Telegram button' : 'Telegram',
            default => 'WhatsApp',
        };
    }

    /** « Disponibilités de janvier – mars 2027 : pas disponible le samedi 16 janv. ; ne sait pas encore pour… » */
    private static function availabilities(\App\Entity\AvailabilityResponse $r): string
    {
        [$annee, $numero] = explode('-T', $r->getPeriod());
        $morceaux = [];
        if ([] !== $r->getUnavailable()) {
            $morceaux[] = 'pas disponible le '.implode(', ', array_map([Synchronizer::class, 'readableDate'], $r->getUnavailable()));
        }
        if ([] !== $r->getUncertain()) {
            $morceaux[] = 'ne sait pas encore pour le '.implode(', ', array_map([Synchronizer::class, 'readableDate'], $r->getUncertain()));
        }

        // « janv. » finit déjà par un point.
        return rtrim(sprintf('Disponibilités de %s : %s', mb_strtolower((new QuarterPeriod((int) $annee, (int) $numero))->label()), [] === $morceaux ? 'disponible tous les samedis' : implode(' ; ', $morceaux)), '.').'.';
    }
}
