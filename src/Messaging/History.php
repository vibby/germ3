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
 * What a person has sent, from the most recent to the oldest: their WhatsApp
 * and Telegram messages, their answers with the buttons (e-mail, Telegram)
 * and their availability answers on the site.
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
     * @return list<array{on: \DateTimeImmutable, by: string, text: string, response: ?Status, day: ?\DateTimeImmutable}>
     */
    public function latest(\App\Entity\Person $person): array
    {
        $rows = [];
        foreach ($this->received->findBy(['person' => $person], ['sentAt' => 'DESC', 'id' => 'DESC'], self::MAX) as $m) {
            $rows[] = [
                'on' => $m->getSentAt(),
                'by' => self::by($m),
                'text' => $m->getText(),
                'response' => $m->getReply(),
                'day' => $m->getDay(),
            ];
        }
        $replies = $this->em->getRepository(\App\Entity\AvailabilityResponse::class)->findBy(['person' => $person], ['answeredAt' => 'DESC'], self::MAX);
        foreach ($replies as $r) {
            $rows[] = ['on' => $r->getAnsweredAt(), 'by' => 'availability page', 'text' => self::availabilities($r), 'response' => null, 'day' => null];
        }
        usort($rows, fn (array $a, array $b) => $b['on'] <=> $a['on']);

        return \array_slice($rows, 0, self::MAX);
    }

    private static function by(\App\Entity\ReceivedMessage $m): string
    {
        $button = '' === $m->getProfileName() && str_contains($m->getExternalId(), ':reponse:');

        return match ($m->getChannel()) {
            \App\Entity\Person::CHANNEL_EMAIL => 'link in an e-mail',
            \App\Entity\Person::CHANNEL_TELEGRAM => $button ? 'Telegram button' : 'Telegram',
            default => 'WhatsApp',
        };
    }

    /** "Disponibilités de janvier – mars 2027 : pas disponible le samedi 16 janv. ; ne sait pas encore pour…" (kept in French) */
    private static function availabilities(\App\Entity\AvailabilityResponse $r): string
    {
        [$year, $number] = explode('-T', $r->getPeriod());
        $parts = [];
        if ([] !== $r->getUnavailable()) {
            $parts[] = 'pas disponible le '.implode(', ', array_map([Synchronizer::class, 'readableDate'], $r->getUnavailable()));
        }
        if ([] !== $r->getUncertain()) {
            $parts[] = 'ne sait pas encore pour le '.implode(', ', array_map([Synchronizer::class, 'readableDate'], $r->getUncertain()));
        }

        // "janv." already ends with a full stop.
        return rtrim(sprintf('Disponibilités de %s : %s', mb_strtolower((new QuarterPeriod((int) $year, (int) $number))->label()), [] === $parts ? 'disponible tous les samedis' : implode(' ; ', $parts)), '.').'.';
    }
}
