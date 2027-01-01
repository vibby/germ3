<?php

namespace App\Whatsapp;

use App\Language\InLanguage;
use App\Messaging\MessageLanguage;

use App\Entity\SentMessage;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Messaging\Messenger;
use App\Messaging\Templates\Templates;
use App\Messaging\Reply;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Repository\AssignmentRepository;
use App\Repository\SentMessageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Reminds everyone, by WhatsApp or by e-mail, what they do on a given Saturday. */
final class Reminders
{
    /**
     * Original text of the template, editable in the settings. It does not say which schedule
     * it is about: religious affiliation is sensitive data.
     */
    public const TEXT = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. Petit rappel : tu es au planning du {{2}} pour {{3}}. En cas d’empêchement, préviens vite ton responsable.';

    /** Example values, asked for by Meta to review the template. */
    public const EXAMPLE = ['Camille', 'samedi 2 janv.', 'sonorisation'];

    /** Automatic reminders: so many days before the service. */
    public const DEADLINES = [14, 3];

    /** Paris hours between which automatic reminders are sent. */
    public const START_HOUR = 9;
    public const END_HOUR = 20;

    public function __construct(
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly \App\Repository\SentMessageRepository $messages,
        private readonly Messenger $messenger,
        private readonly WhatsappSettings $settings,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly Templates $templates,
    ) {
    }

    /**
     * Hourly task run: reminds each person on duty 14 days ahead, then 3 days
     * ahead. A reminder already sent since the deadline, even by hand, is
     * enough. A refused sending is tried again the next day.
     *
     * @return array{sent: int, errors: list<string>}
     */
    public function sendDue(): array
    {
        $result = ['sent' => 0, 'errors' => []];
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        $time = (int) $now->format('G');
        if ($time < self::START_HOUR || $time >= self::END_HOUR) {
            return $result;
        }
        $today = new \DateTimeImmutable($now->format('Y-m-d'));

        $days = $this->assignments->createQueryBuilder('a')
            ->select('IDENTITY(a.quarter) AS quarter, a.date AS day')->distinct()
            ->where('a.person IS NOT NULL AND a.date >= :start AND a.date <= :end')
            ->setParameter('start', $today, Types::DATE_IMMUTABLE)
            ->setParameter('end', $today->modify(sprintf('+%d days', max(self::DEADLINES))), Types::DATE_IMMUTABLE)
            ->orderBy('a.date')
            ->getQuery()->getResult();
        foreach ($days as ['quarter' => $id, 'day' => $day]) {
            $quarter = $this->em->find(\App\Entity\Quarter::class, $id);
            $date = $day->format('Y-m-d');
            $dueDate = $this->deadline($day, $today);
            $reminders = $this->preparedOne($quarter, $date);
            $chosen = [];
            foreach ($reminders as $personId => $reminder) {
                if (null === $reminder['absence'] && Status::Refused !== $reminder['status'] && $this->isDue($reminder['person'], $day, $dueDate, $now)) {
                    $chosen[$personId] = $reminder['last']?->getId() ?? 0;
                }
            }
            if ([] === $chosen) {
                continue;
            }
            $sending = $this->send($quarter, $date, $chosen);
            $result['sent'] += $sending['sent'];
            $result['errors'] = [...$result['errors'], ...array_map(fn (string $e) => sprintf('Rappel du %s, %s', Synchronizer::readableDate($date), $e), $sending['errors'])];
        }

        return $result;
    }

    /** The start of the current deadline: D-14, or D-3 once that day has come. */
    private function deadline(\DateTimeImmutable $day, \DateTimeImmutable $today): \DateTimeImmutable
    {
        $dueDates = self::DEADLINES;
        sort($dueDates);
        foreach ($dueDates as $days) {
            $start = $day->modify(sprintf('-%d days', $days));
            if ($start <= $today) {
                return $start;
            }
        }

        return $day;
    }

    /** No successful reminder since the start of the deadline, nor a failure in the last 24 hours. */
    private function isDue(\App\Entity\Person $person, \DateTimeImmutable $day, \DateTimeImmutable $dueDate, \DateTimeImmutable $now): bool
    {
        $start = new \DateTimeImmutable($dueDate->format('Y-m-d'), new \DateTimeZone('Europe/Paris'));
        foreach ($this->messages->findBy(['person' => $person, 'date' => $day, 'subject' => null, 'request' => null]) as $message) {
            $succeeded = null === $message->getError();
            if (($succeeded && $message->getCreatedAt() >= $start) || (!$succeeded && $message->getCreatedAt() > $now->modify('-1 day'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * One reminder per person, even if they hold several positions.
     *
     * @return array<int, array{person: \App\Entity\Person, parameters: callable(string): list<string>, text: string, absence: ?string, status: Status, last: ?\App\Entity\SentMessage, failed: ?string}>
     */
    public function preparedOne(\App\Entity\Quarter $quarter, string $date): array
    {
        $day = new \DateTimeImmutable($date);
        $duties = $people = $statuses = [];
        foreach ($this->assignments->findBy(['quarter' => $quarter, 'date' => $day]) as $a) {
            if (null !== $p = $a->getPerson()) {
                $people[$p->getId()] = $p;
                $statuses[$p->getId()][$a->getStatus()->value] = $a->getStatus();
                $duties[$p->getId()][$a->getDuty()->getRank().'-'.$a->getDuty()->getId()] = mb_strtolower($a->getDuty()->getLabel());
            }
        }
        uasort($people, fn (\App\Entity\Person $a, \App\Entity\Person $b) => $a->getName() <=> $b->getName());

        $reminders = [];
        foreach ($people as $id => $person) {
            ksort($duties[$id], \SORT_NATURAL);
            $labels = array_unique($duties[$id]);
            $firstName = (string) $person->getFirstName();
            $parameters = static fn (string $language): array => [$firstName, MessageLanguage::day($date, $language), MessageLanguage::list($labels, $language)];
            $mostRecent = $this->messages->findOneBy(['person' => $person, 'date' => $day], ['id' => 'DESC']);
            $reminders[$id] = [
                'person' => $person,
                'parameters' => $parameters,
                'text' => $this->templates->fill('rappel', $parameters(InLanguage::of($person)), InLanguage::of($person)),
                'absence' => $this->messenger->obstacle($person),
                'status' => 1 === \count($statuses[$id]) ? reset($statuses[$id]) : Status::Planned,
                'last' => $this->messages->findOneBy(['person' => $person, 'date' => $day, 'error' => null], ['id' => 'DESC']),
                'failed' => $mostRecent?->getError(),
            ];
        }

        return $reminders;
    }

    /**
     * @param array<int, int> $chosen person => last message shown (0: none). If there has been
     *                                another since, the form has already been sent.
     *
     * @return array{sent: int, errors: list<string>}
     */
    public function send(\App\Entity\Quarter $quarter, string $date, array $chosen): array
    {
        $sentOnes = 0;
        $errors = [];
        foreach ($this->preparedOne($quarter, $date) as $id => $reminder) {
            if (!isset($chosen[$id]) || null !== $reminder['absence'] || ($reminder['last']?->getId() ?? 0) !== $chosen[$id]) {
                continue;
            }
            $message = new \App\Entity\SentMessage($reminder['person'], new \DateTimeImmutable($date), $reminder['text'], $this->clock->now());
            try {
                $this->messenger->send($message, 'rappel', $reminder['parameters'], null, [Reply::CONFIRMED, Reply::NO_LONGER_AVAILABLE]);
                ++$sentOnes;
            } catch (SendRefused $e) {
                $message->failed($e->getMessage());
                $errors[] = sprintf('%s : %s', $reminder['person']->getName(), $e->getMessage());
            }
            // Saved at once: a stop along the way does not forget what was sent.
            $this->em->persist($message);
            $this->em->flush();
        }

        return ['sent' => $sentOnes, 'errors' => $errors];
    }

}
