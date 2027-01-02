<?php

namespace App\Whatsapp;

use App\Entity\Alert;
use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\ReceivedMessage;
use App\Entity\ReplacementRequest;
use App\Entity\SentMessage;
use App\Language\InLanguage;
use App\Messaging\MessageLanguage;
use App\Messaging\Messenger;
use App\Messaging\Reply;
use App\Messaging\Templates\Templates;
use App\Planning\Alerts;
use App\Planning\Availability\Availabilities;
use App\Planning\Grid\Text;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Repository\AssignmentRepository;
use App\Repository\PersonRepository;
use App\Repository\ReplacementRequestRepository;
use App\Repository\SentMessageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * After a withdrawal, offers the slot (WhatsApp or e-mail) to everyone who
 * holds the position, is available that Saturday and is not already on duty.
 * The first one who accepts takes the slot, in the database and in the Google Sheet.
 */
final class Replacements
{
    /** Template to have approved by Meta (Settings › WhatsApp). */
    public const TEMPLATE = 'demande_remplacement';
    public const TEXT = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. {{2}} ne peut plus être au poste {{3}} le {{4}}. Peux-tu le remplacer ?';
    public const EXAMPLE = ['Camille', 'Noah', 'sonorisation', 'samedi 2 janv'];
    public const BUTTON_YES = 'Je le remplace';
    public const BUTTON_NO = 'Pas cette fois';

    /** The whole message, in capitals, without accents or punctuation, in each language of the messages. */
    private const YES = [
        'JE LE REMPLACE', 'JE LA REMPLACE', 'OUI', 'OK', 'D ACCORD', 'JE PEUX',
        'I LL REPLACE THEM', 'I WILL REPLACE THEM', 'YES', 'I CAN',
        'ICH VERTRETE', 'JA', 'ICH KANN',
        'LO SUSTITUYO', 'LA SUSTITUYO', 'SI', 'PUEDO',
        'EU SUBSTITUO', 'SIM', 'POSSO',
    ];

    /** Time left to volunteers, at most. */
    private const DELAY = '+48 hours';

    public function __construct(
        private readonly PersonRepository $people,
        private readonly AssignmentRepository $assignments,
        private readonly ReplacementRequestRepository $requests,
        private readonly SentMessageRepository $sent,
        private readonly Availabilities $availabilities,
        private readonly Synchronizer $synchronizer,
        private readonly Messenger $messenger,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly \App\Planning\History\ChangeContext $history,
        private readonly Templates $templates,
        private readonly \App\Messaging\Outgoing $outgoing,
        private readonly Alerts $alerts,
    ) {
    }

    /**
     * Who can replace: the position and its venue, available that week (no answer: yes),
     * not already on duty that day, and reachable through their channel.
     *
     * @return list<Person>
     */
    public function candidates(Assignment $slot): array
    {
        $date = $slot->getDate()->format('Y-m-d');
        $busy = [];
        foreach ($this->assignments->findBy(['date' => $slot->getDate()]) as $other) {
            if (null !== $other->getPerson()) {
                $busy[$other->getPerson()->getId()] = true;
            }
        }

        return array_values(array_filter(
            $this->people->findBy([], ['name' => 'ASC']),
            fn (Person $p) => $p->canHold($slot->getDuty())
                && !isset($busy[$p->getId()])
                && null === $this->messenger->obstacle($p)
                && $this->availabilities->isAvailable($p, $slot->getDuty()->saturdayOf($date)),
        ));
    }

    /**
     * Sends the request to the candidates.
     *
     * @return int number of people reached; 0: no request (no candidate, Saturday passed)
     */
    public function request(Assignment $slot): int
    {
        $now = $this->clock->now();
        if ($slot->getDate()->format('Y-m-d') < $now->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d')
            || null !== $this->requests->pendingFor($slot)) {
            return 0;
        }
        $candidates = $this->candidates($slot);
        if ([] === $candidates) {
            return 0;
        }

        $request = new ReplacementRequest($slot, $slot->getPerson(), $now, $this->deadline($slot, $now));
        $this->em->persist($request);
        $this->em->flush();

        $reached = 0;
        foreach ($candidates as $candidate) {
            $names = [self::firstName($candidate), null === $slot->getPerson() ? $slot->getNameInSheet() : self::firstName($slot->getPerson()), self::duty($slot)];
            $date = $slot->getDate()->format('Y-m-d');
            // The template puts a full stop after the date: "janv." already gives one.
            $parameters = static fn (string $language): array => [...$names, rtrim(MessageLanguage::day($date, $language), '.')];
            $message = (new SentMessage($candidate, $slot->getDate(), $this->templates->fill('remplacement', $parameters('fr'))))
                ->forRequest($request);
            try {
                $this->messenger->send($message, 'remplacement', $parameters, null, [Reply::REPLACES]);
                ++$reached;
            } catch (SendRefused $e) {
                $message->failed($e->getMessage());
            }
            $this->em->persist($message);
            $this->em->flush();
        }
        if (0 === $reached) {
            $request->end(ReplacementRequest::CANCELLED, $now);
            $this->em->flush();
        }

        return $reached;
    }

    /** Answer to a request: "Je le remplace" or "Pas cette fois" button. */
    public function answer(ReceivedMessage $received, SentMessage $sent): void
    {
        if (self::accepts($received->getText())) {
            $this->accept($sent, 'WhatsApp reply', true);
        }
    }

    /**
     * The person who received this request takes the slot, if it is still free.
     *
     * @param string $by         "e-mail reply"… for the alert, a translation key
     * @param bool   $writeReply also send the answer by message; otherwise, the caller shows it
     *
     * @return string what they are told
     */
    public function accept(SentMessage $sent, string $by, bool $writeReply = false): string
    {
        $reply = fn (string $text): string => $writeReply ? $this->write($sent->getPerson(), $text) : $text;
        $request = $sent->getRequest();
        $person = $sent->getPerson();
        if (null === $request) {
            return '';
        }
        $slot = $request->getAssignment();
        $now = $this->clock->now();
        // What the person is told, in their language, with the date written in it.
        $say = fn (Person $to, string $text, array $values = []): string => $this->outgoing->to($to, $text, [
            '%name%' => self::firstName($to),
            '%date%' => MessageLanguage::day($slot->getDate()->format('Y-m-d'), InLanguage::of($to)),
            ...self::texts($values),
        ]);

        if (!$request->isOpen()) {
            return $reply($say($person, 'Thank you %name%! The place on %date% is already taken.'));
        }
        // The coordinator may have corrected the Sheet in the meantime.
        if ($slot->getPerson() !== $request->getAbsentee()) {
            $request->end(ReplacementRequest::CANCELLED, $now);
            $this->em->flush();

            return $reply($say($person, 'Thank you %name%! A coordinator has already found someone for %date%.'));
        }
        if ([] !== $this->assignments->findBy(['date' => $slot->getDate(), 'person' => $person])) {
            return $reply($say($person, 'Thank you %name%! You are already on the schedule on %date%, a coordinator will look into it.'));
        }

        try {
            $written = $this->history->during(\App\Planning\History\Channel::Replacement, $person->getName(), fn () => $this->synchronizer->replace($slot, $person, Status::Confirmed));
        } catch (\Throwable $e) {
            $this->logger->warning('Replacement not written: {error}', ['error' => $e->getMessage()]);
            $written = false;
            $this->alerts->add($slot->getQuarter(), 'On %date%, %duty%: %name% wants to replace %absentee%, but the Google Sheet could not be changed (%error%). Do it by hand.', [
                '%date%' => Alerts::day($slot->getDate()->format('Y-m-d')), '%duty%' => mb_strtolower($slot->getDuty()->getLabel()),
                '%name%' => self::firstName($person), '%absentee%' => $this->absenteeName($request), '%error%' => $e->getMessage(),
            ], $slot->getDuty());
        }
        if (!$written) {
            $request->end(ReplacementRequest::CANCELLED, $now);
            $this->em->flush();

            return $reply($say($person, 'Thank you %name%! A coordinator will get back to you about %date%.'));
        }

        $request->fill($person, $now);
        $this->alerts->add($slot->getQuarter(), 'On %date%, %duty%: %name% replaces %absentee% (%by%).', [
            '%date%' => Alerts::day($slot->getDate()->format('Y-m-d')), '%duty%' => mb_strtolower($slot->getDuty()->getLabel()),
            '%name%' => self::firstName($person), '%absentee%' => $this->absenteeName($request), '%by%' => Alerts::trans($by),
        ], $slot->getDuty());
        $this->em->flush();

        $thanks = $reply($say($person, 'Thank you %name%! Noted: on %date%, you are on %duty%.', ['%duty%' => self::duty($slot)]));
        foreach ($this->sent->findBy(['request' => $request]) as $other) {
            if ($other->getPerson() !== $person && null !== $other->getExternalId()) {
                $this->write($other->getPerson(), $say($other->getPerson(), 'It’s settled for %date%, someone has taken the place. Thank you %name%!'));
            }
        }

        return $thanks;
    }

    /**
     * Requests with no volunteer by the deadline: the coordinator is told.
     *
     * @return int number of requests closed
     */
    public function closeExpired(): int
    {
        $now = $this->clock->now();
        $closes = 0;
        foreach ($this->requests->overdue($now) as $request) {
            $slot = $request->getAssignment();
            $request->end(ReplacementRequest::UNANSWERED, $now);
            $this->alerts->add($slot->getQuarter(), 'On %date%, %duty%: nobody agreed to replace %absentee%. Find a replacement and correct the Google Sheet.', [
                '%date%' => Alerts::day($slot->getDate()->format('Y-m-d')), '%duty%' => mb_strtolower($slot->getDuty()->getLabel()), '%absentee%' => $this->absenteeName($request),
            ], $slot->getDuty());
            ++$closes;
        }
        $this->em->flush();

        return $closes;
    }

    /** Does the answer accept? "Pas cette fois" or another text: no. */
    public static function accepts(string $text): bool
    {
        $text = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Text::key($text)));

        return \in_array($text, self::YES, true);
    }

    /** 48 hours at most, and at the latest the day before the Saturday at 8 pm. */
    private function deadline(Assignment $slot, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $eve = new \DateTimeImmutable($slot->getDate()->format('Y-m-d').' 20:00', new \DateTimeZone('Europe/Paris'));
        $dueDate = min($now->modify(self::DELAY), $eve->modify('-1 day'));

        // Last-minute withdrawal: a few hours all the same.
        return $dueDate > $now ? $dueDate : $now->modify('+3 hours');
    }

    /** By WhatsApp, only possible within the 24 hours after a message from the person. A refusal is ignored. */
    private function write(Person $person, string $text): string
    {
        $this->messenger->write($person, $text);

        return $text;
    }

    private function absenteeName(ReplacementRequest $request): string
    {
        return null === $request->getAbsentee() ? $request->getAssignment()->getNameInSheet() : self::firstName($request->getAbsentee());
    }

    private static function firstName(Person $person): string
    {
        return $person->getFirstName();
    }

    /** "sonorisation": positions are free-form, the article is avoided. */
    private static function duty(Assignment $slot): string
    {
        return mb_strtolower($slot->getDuty()->getLabel());
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<string, int|string>
     */
    private static function texts(array $values): array
    {
        $texts = [];
        foreach ($values as $name => $value) {
            $texts[(string) $name] = \is_int($value) ? $value : (\is_scalar($value) ? (string) $value : '');
        }

        return $texts;
    }
}
