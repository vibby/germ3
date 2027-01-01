<?php

namespace App\Whatsapp;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Planning\Availability\Availabilities;
use App\Planning\Grid\Text;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterPeriod;
use Doctrine\DBAL\Types\Types;
use App\Repository\AssignmentRepository;
use App\Repository\ReceivedMessageRepository;
use App\Repository\SentMessageRepository;
use App\Repository\PersonRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Understands the answers to reminders: confirmation or withdrawal.
 *
 * Only the buttons and a few short answers are recognised. At the slightest
 * doubt, the message is left for the coordinator to read. The Sheet is not changed.
 * A withdrawal starts a replacement request (see Replacements).
 */
final class Replies
{
    /** "Quick reply" buttons of the reminder template. */
    public const BUTTON_YES = 'Je confirme';
    public const BUTTON_NO = 'Je ne suis plus disponible';

    /**
     * The whole message, in capitals, without accents or punctuation: the buttons and a few short
     * answers, in each language of the messages.
     */
    private const YES = [
        'JE CONFIRME', 'OUI', 'OUI JE CONFIRME', 'OK', 'D ACCORD',
        'I CONFIRM', 'YES', 'YES I CONFIRM',
        'ICH BESTATIGE', 'JA',
        'CONFIRMO', 'SI', 'SIM',
    ];
    /** Answers to the quarter's services message. */
    private const ALL_GOOD = [
        'TOUT EST BON', 'C EST BON', 'OUI', 'OK', 'D ACCORD', 'JE CONFIRME', 'PARFAIT', 'MERCI',
        'ALL GOOD', 'YES', 'I CONFIRM', 'PERFECT', 'THANKS', 'THANK YOU',
        'ALLES GUT', 'JA', 'ICH BESTATIGE', 'PERFEKT', 'DANKE',
        'TODO BIEN', 'SI', 'CONFIRMO', 'PERFECTO', 'GRACIAS',
        'ESTA TUDO BEM', 'TUDO BEM', 'SIM', 'PERFEITO', 'OBRIGADO', 'OBRIGADA',
    ];

    private const NO = [
        'JE NE SUIS PLUS DISPONIBLE', 'JE NE SUIS PAS DISPONIBLE', 'PLUS DISPONIBLE', 'JE NE PEUX PAS', 'JE PEUX PAS', 'NON', 'NON JE NE PEUX PAS',
        'I M NO LONGER AVAILABLE', 'I AM NO LONGER AVAILABLE', 'NO', 'I CAN T', 'I CANNOT',
        'ICH BIN NICHT MEHR VERFUGBAR', 'NEIN', 'ICH KANN NICHT',
        'YA NO ESTOY DISPONIBLE', 'NO PUEDO',
        'JA NAO ESTOU DISPONIVEL', 'NAO', 'NAO POSSO',
    ];

    public function __construct(
        private readonly \App\Repository\ReceivedMessageRepository $received,
        private readonly \App\Repository\SentMessageRepository $sent,
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly \App\Repository\PersonRepository $people,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly Replacements $replacements,
        private readonly LoggerInterface $logger,
        private readonly Availabilities $availabilities,
        private readonly \App\Planning\Alerts $alerts,
    ) {
    }

    /**
     * To call before saving the message.
     *
     * @param bool                     $quoted   the message answers a specific message
     * @param ?\App\Entity\SentMessage $reminder that message, if it is one of our reminders
     */
    public function handle(\App\Entity\ReceivedMessage $message, bool $quoted, ?\App\Entity\SentMessage $reminder): void
    {
        $response = self::understand($message->getText());
        $person = $message->getPerson();
        if (null === $response || null === $person || ($quoted && null === $reminder)) {
            return;
        }
        $today = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
        $day = $reminder?->getDate() ?? $this->onlyRemindedDay($message, $today);
        if (null === $day || $day < $today) {
            return;
        }
        $slots = $this->assignments->findBy(['person' => $person, 'date' => $day]);
        $prior = $this->received->lastReply($person, $day);
        // A lone "ok" after a first answer may be about something else.
        if ([] === $slots || (null !== $prior && !$quoted && Status::Confirmed === $response)) {
            return;
        }

        $message->understand($response, $day);
        // Meta may deliver out of order: the answer written last wins.
        if (null === $prior || $prior->getSentAt() <= $message->getSentAt()) {
            $this->apply($slots, $response);
        }
    }

    /**
     * "Tout est bon", in answer to the quarter's services message: all the
     * person's upcoming slots, this quarter, are confirmed. Another text is
     * left for the coordinator to read.
     */
    public function allGood(\App\Entity\ReceivedMessage $message, \App\Entity\SentMessage $sending): void
    {
        $text = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Text::key($message->getText())));
        if (!\in_array($text, self::ALL_GOOD, true)) {
            return;
        }
        $slots = $this->confirmQuarter($sending);
        if ([] !== $slots) {
            $message->understand(Status::Confirmed, $slots[0]->getDate());
        }
    }

    /**
     * Confirms the upcoming slots, still planned, of this services message's quarter.
     *
     * @return list<\App\Entity\Assignment> the slots confirmed, by date
     */
    public function confirmQuarter(\App\Entity\SentMessage $sending): array
    {
        $today = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
        $period = QuarterPeriod::containing($sending->getDate()->format('Y-m-d'));
        $slots = $this->assignments->createQueryBuilder('a')
            ->where('a.person = :person AND a.date >= :start AND a.date < :end AND a.status = :planned')
            ->setParameter('person', $sending->getPerson())
            ->setParameter('start', max($today, $period->start()), Types::DATE_IMMUTABLE)
            ->setParameter('end', $period->next()->start(), Types::DATE_IMMUTABLE)
            ->setParameter('planned', Status::Planned)
            ->orderBy('a.date')
            ->getQuery()->getResult();
        foreach ($slots as $slot) {
            $slot->setStatus(Status::Confirmed);
        }

        return $slots;
    }

    /**
     * After a new answer on the availability page: an upcoming Saturday where
     * the person is placed but no longer available counts as a withdrawal.
     *
     * @return int number of days freed
     */
    public function withdrawUnavailable(\App\Entity\Person $person, QuarterPeriod $period): int
    {
        $today = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
        $byDay = [];
        foreach ($this->assignments->findBy(['person' => $person]) as $slot) {
            $date = $slot->getDate()->format('Y-m-d');
            if ($slot->getDate() >= $today && Status::Refused !== $slot->getStatus()
                && QuarterPeriod::containing($slot->getDuty()->saturdayOf($date))->code() === $period->code()
                && !$this->availabilities->isAvailable($person, $slot->getDuty()->saturdayOf($date))) {
                $byDay[$date][] = $slot;
            }
        }
        ksort($byDay);
        foreach ($byDay as $slots) {
            $this->apply($slots, Status::Refused);
        }
        $this->em->flush();

        return \count($byDay);
    }

    /** A short answer (yes, no, all good…), even if it changed nothing: it is not a message to answer. */
    public static function isShortReply(string $text): bool
    {
        $key = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Text::key($text)));

        return null !== self::understand($text) || \in_array($key, self::ALL_GOOD, true);
    }

    private static function understand(string $text): ?Status
    {
        $text = trim((string) preg_replace('/[^\p{L}\p{N}\[\]]+/u', ' ', Text::key($text)));

        return match (true) {
            \in_array($text, self::YES, true) => Status::Confirmed,
            \in_array($text, self::NO, true) => Status::Refused,
            default => null,
        };
    }

    /** Without a quoted reminder, there must be a single possible Saturday and a number that is not shared. */
    private function onlyRemindedDay(\App\Entity\ReceivedMessage $message, \DateTimeImmutable $today): ?\DateTimeImmutable
    {
        $number = $message->getPhone() ?? $message->getPerson()->getPhone();
        if (null !== $number && $this->people->count(['phone' => $number]) > 1) {
            return null;
        }
        $days = $this->sent->remindedDays($message->getPerson(), $today);

        return 1 === \count($days) ? $days[0] : null;
    }

    /**
     * Confirmation or withdrawal. A withdrawal frees the slot, tells the
     * coordinator and asks for a replacement. The flush is up to the caller.
     *
     * @param non-empty-list<\App\Entity\Assignment> $slots of the same person, on the same day
     */
    public function apply(array $slots, Status $response): void
    {
        $duties = $changed = [];
        $wasWithdrawn = false;
        foreach ($slots as $slot) {
            if ($response === $slot->getStatus()) {
                continue;
            }
            $wasWithdrawn = $wasWithdrawn || Status::Refused === $slot->getStatus();
            $slot->setStatus($response);
            $duties[] = mb_strtolower($slot->getDuty()->getLabel());
            $changed[] = $slot;
        }
        if ([] === $duties || (Status::Confirmed === $response && !$wasWithdrawn)) {
            return;
        }
        $reached = 0;
        if (Status::Refused === $response) {
            foreach ($changed as $slot) {
                try {
                    $reached += $this->replacements->request($slot);
                } catch (\Throwable $e) {
                    // Receiving the message must not fail.
                    $this->logger->warning('Replacement request not sent: {error}', ['error' => $e->getMessage()]);
                }
            }
        }
        $this->alerts->add($slots[0]->getQuarter(), match (true) {
            Status::Refused !== $response => 'On %date%, %duty%: %name% is available after all.',
            $reached > 0 => 'On %date%, %duty%: %name% can’t come. The place is offered by WhatsApp to %count% available person(s).',
            default => 'On %date%, %duty%: %name% can’t come, and nobody available could be told. Find a replacement and correct the Google Sheet.',
        }, [
            '%date%' => \App\Planning\Alerts::day($slots[0]->getDate()->format('Y-m-d')),
            '%duty%' => \App\Planning\Alerts::list(array_values(array_unique($duties))),
            '%name%' => $slots[0]->getPerson()->getFirstName(),
            '%count%' => (string) $reached,
        ], $slots[0]->getDuty());
    }
}
