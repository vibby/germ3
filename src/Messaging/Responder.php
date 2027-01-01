<?php

namespace App\Messaging;

use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use Doctrine\ORM\EntityManagerInterface;
use App\Planning\Status;
use App\Repository\AssignmentRepository;
use App\Whatsapp\Replacements;
use App\Whatsapp\Replies;
use Psr\Clock\ClockInterface;

/**
 * Applies an answer given through an e-mail link or a Telegram button:
 * the original message is certain, the answer is one of those it offers.
 */
final class Responder
{
    public function __construct(
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly Replies $replies,
        private readonly Replacements $replacements,
        private readonly ClockInterface $clock,
        private readonly EntityManagerInterface $em,
        private readonly Outgoing $outgoing,
    ) {
    }

    /** @return list<string> the answers this message offers */
    public function possible(\App\Entity\SentMessage $message): array
    {
        return match (true) {
            null !== $message->getRequest() => [Reply::REPLACES],
            \App\Entity\SentMessage::SUBJECT_SERVICES === $message->getSubject() => [Reply::ALL_GOOD],
            $message->isReminder() => [Reply::CONFIRMED, Reply::NO_LONGER_AVAILABLE],
            default => [],
        };
    }

    /** The message's Saturday has passed: nothing left to answer (except "all good", which holds for what follows). */
    public function isPast(\App\Entity\SentMessage $message, string $response): bool
    {
        $today = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));

        return Reply::ALL_GOOD !== $response && $message->getDate() < $today;
    }

    /**
     * The flush is up to the caller.
     *
     * @param string $channel Person::CHANNEL_EMAIL (link in an e-mail) or CHANNEL_TELEGRAM (button)
     *
     * @return string the thank-you word, to show to the person
     */
    public function apply(\App\Entity\SentMessage $message, string $response, string $channel): string
    {
        $person = $message->getPerson();
        // Kept as a message from the person: it can be read in Messages and on their record.
        $received = \App\Entity\ReceivedMessage::buttonReply($channel, $message->getPerson(), Reply::label($response), $this->clock->now());
        if (Reply::REPLACES !== $response) {
            $received->understand(Reply::NO_LONGER_AVAILABLE === $response ? Status::Refused : Status::Confirmed, $message->getDate());
        }
        $this->em->persist($received);
        $by = \App\Entity\Person::CHANNEL_TELEGRAM === $channel ? 'réponse Telegram' : 'réponse par e-mail';

        if (Reply::REPLACES === $response) {
            return $this->replacements->accept($message, $by);
        }
        if (Reply::ALL_GOOD === $response) {
            $slots = $this->replies->confirmQuarter($message);

            return [] === $slots ? $this->outgoing->to($person, 'Thank you! There was nothing more to confirm.') : $this->outgoing->to($person, 'Thank you! %count% service(s) confirmed.', ['%count%' => \count($slots)]);
        }
        $slots = $this->assignments->findBy(['person' => $message->getPerson(), 'date' => $message->getDate()]);
        if ([] === $slots) {
            return $this->outgoing->to($person, 'You are no longer on the schedule that day. Thank you all the same!');
        }
        $status = Reply::CONFIRMED === $response ? Status::Confirmed : Status::Refused;
        $this->replies->apply($slots, $status);

        return Status::Confirmed === $status
            ? $this->outgoing->to($person, 'Thank you, it’s confirmed!')
            : $this->outgoing->to($person, 'Noted: your place is free again, and your coordinator has been told. Thank you for letting us know.');
    }
}
