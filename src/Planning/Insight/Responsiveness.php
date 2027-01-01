<?php

namespace App\Planning\Insight;

use App\Entity\Assignment;
use App\Entity\AvailabilityLink;
use App\Entity\AvailabilityResponse;
use App\Entity\Duty;
use App\Entity\Person;
use App\Entity\SentMessage;
use App\Messaging\Messenger;
use App\Planning\Quarter\QuarterPeriod;
use App\Planning\Status;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Who answers and who cannot be reached: answers to the availability requests of the last quarters,
 * answers to the service reminders of the last months, the reason a person cannot be written to,
 * and the last message that did not arrive. To know whom to call in person.
 */
final class Responsiveness
{
    /** Quarters looked at for the availability requests, the coming one included. */
    public const QUARTERS = 4;
    /** Months looked at for the reminders. */
    public const MONTHS = 6;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Messenger $messenger,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param list<Duty> $duties the positions looked at (a department's, or all)
     *
     * @return list<array{person: Person, asked: int, answered: int, silent: bool, reminders: int, replied: int, obstacle: ?string, undelivered: ?SentMessage}>
     */
    public function of(array $duties): array
    {
        $now = $this->clock->now();
        $today = $now->setTimezone(new \DateTimeZone('Europe/Paris'));
        // The coming quarter (its link leaves a month before) and the ones before it.
        $periods = [QuarterPeriod::nextAfter($today)];
        for ($i = 1; $i < self::QUARTERS; ++$i) {
            $periods[] = $periods[$i - 1]->previous();
        }
        $codes = array_map(static fn (QuarterPeriod $p) => $p->code(), $periods);

        $asked = $answered = [];
        foreach ($this->em->getRepository(AvailabilityLink::class)->findBy(['period' => $codes]) as $link) {
            $asked[$link->getPerson()->getId()][$link->getPeriod()] = true;
        }
        foreach ($this->em->getRepository(AvailabilityResponse::class)->findBy(['period' => $codes]) as $response) {
            $answered[$response->getPerson()->getId()][$response->getPeriod()] = true;
        }

        $since = $now->modify(sprintf('-%d months', self::MONTHS));
        $reminders = $lastFailure = $lastMessage = [];
        foreach ($this->em->getRepository(SentMessage::class)->findBy([], ['createdAt' => 'ASC', 'id' => 'ASC']) as $message) {
            $id = $message->getPerson()->getId();
            $lastMessage[$id] = $message;
            if ($message->isReminder() && null !== $message->getExternalId() && $message->getCreatedAt() >= $since) {
                $reminders[$id][$message->getDate()->format('Y-m-d')] = true;
            }
        }
        foreach ($lastMessage as $id => $message) {
            if (null !== $message->getError()) {
                $lastFailure[$id] = $message;
            }
        }
        // A reminder is answered when the service it is about is confirmed or given up.
        $settled = [];
        foreach ($this->em->getRepository(Assignment::class)->findAll() as $a) {
            if (null !== $a->getPerson() && Status::Planned !== $a->getStatus()) {
                $settled[$a->getPerson()->getId()][$a->getDate()->format('Y-m-d')] = true;
            }
        }

        $rows = [];
        foreach ($this->em->getRepository(Person::class)->findBy([], ['name' => 'ASC']) as $person) {
            if ([] === array_filter($duties, static fn (Duty $d) => $person->canHold($d))) {
                continue;
            }
            $id = $person->getId();
            $personAsked = array_values(array_filter($codes, static fn (string $c) => isset($asked[$id][$c])));
            // The two last requests (the most recent first) left without an answer.
            $lastTwo = \array_slice($personAsked, 0, 2);
            $rows[] = [
                'person' => $person,
                'asked' => \count($personAsked),
                'answered' => \count(array_filter($personAsked, static fn (string $c) => isset($answered[$id][$c]))),
                'silent' => 2 === \count($lastTwo) && [] === array_filter($lastTwo, static fn (string $c) => isset($answered[$id][$c])),
                'reminders' => \count($reminders[$id] ?? []),
                'replied' => \count(array_intersect_key($reminders[$id] ?? [], $settled[$id] ?? [])),
                'obstacle' => $this->messenger->obstacle($person),
                'undelivered' => $lastFailure[$id] ?? null,
            ];
        }
        // Those to call first: unreachable, then silent, then the least answering.
        usort($rows, static fn (array $a, array $b) => [
            null === $b['obstacle'] && null === $b['undelivered'] ? 0 : 1, $b['silent'], self::rate($a), $a['person']->getName(),
        ] <=> [
            null === $a['obstacle'] && null === $a['undelivered'] ? 0 : 1, $a['silent'], self::rate($b), $b['person']->getName(),
        ]);

        return $rows;
    }

    /**
     * Share of the requests answered, 1 when nothing was asked.
     *
     * @param array{asked: int, reminders: int, answered: int, replied: int} $row
     */
    private static function rate(array $row): float
    {
        $asked = $row['asked'] + $row['reminders'];

        return 0 === $asked ? 1.0 : ($row['answered'] + $row['replied']) / $asked;
    }
}
