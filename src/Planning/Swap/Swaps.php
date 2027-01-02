<?php

namespace App\Planning\Swap;

use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\SentMessage;
use App\Entity\SwapProposal;
use App\Language\InLanguage;
use App\Messaging\MessageLanguage;
use App\Messaging\Messenger;
use App\Messaging\Outgoing;
use App\Messaging\Templates\Templates;
use App\Planning\Alerts;
use App\Planning\Availability\Availabilities;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Whatsapp\SendRefused;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Two volunteers exchange services without going through the coordinator: one offers, from their
 * page, one of their services against one of a colleague's; the colleague accepts or refuses from
 * theirs. Once accepted, both services change hands in germ and in the Google Sheet, and the
 * coordinator of each position is told.
 */
final class Swaps
{
    /** Template to have approved by Meta (Settings › WhatsApp). */
    public const TEMPLATE = 'proposition_echange';
    public const TEXT = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. {{2}} te propose d’échanger un service : tu prendrais le sien, {{3}}, et lui donnerais le tien, {{4}}. Ouvre le lien pour accepter ou refuser.';
    public const EXAMPLE = ['Camille', 'Noah', 'samedi 9 janv. (sonorisation)', 'samedi 16 janv. (vidéo)'];
    public const BUTTON = 'Voir l’échange';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Availabilities $availabilities,
        private readonly Messenger $messenger,
        private readonly Templates $templates,
        private readonly Outgoing $outgoing,
        private readonly Synchronizer $synchronizer,
        private readonly Alerts $alerts,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly \App\Planning\History\ChangeContext $history,
        private readonly \App\Messaging\PersonalLinks $links,
    ) {
    }

    /**
     * The colleagues' services this one could be exchanged against: each can hold the other's
     * position, is free and available that day, and the colleague can be written to. The same
     * position first.
     *
     * @return list<Assignment>
     */
    public function options(Assignment $given): array
    {
        $requester = $given->getPerson();
        if (null === $requester || !$this->isOpen($given)) {
            return [];
        }
        $busy = $this->busyDays();
        $options = [];
        foreach ($this->upcoming() as $taken) {
            $colleague = $taken->getPerson();
            if (null === $colleague || $colleague === $requester || $taken->getDate() == $given->getDate()) {
                continue;
            }
            $givenDay = $given->getDate()->format('Y-m-d');
            $takenDay = $taken->getDate()->format('Y-m-d');
            if (!$requester->canHold($taken->getDuty()) || !$colleague->canHold($given->getDuty())
                || isset($busy[$requester->getId()][$takenDay]) || isset($busy[$colleague->getId()][$givenDay])
                || !$this->availabilities->isAvailable($requester, $taken->getDuty()->saturdayOf($takenDay))
                || !$this->availabilities->isAvailable($colleague, $given->getDuty()->saturdayOf($givenDay))
                || null !== $this->messenger->obstacle($colleague)) {
                continue;
            }
            $options[] = $taken;
        }
        usort($options, static fn (Assignment $a, Assignment $b) => [$a->getDuty() !== $given->getDuty(), $a->getDate(), $a->getPerson()?->getName()] <=> [$b->getDuty() !== $given->getDuty(), $b->getDate(), $b->getPerson()?->getName()]);

        return $options;
    }

    /** @return string what the requester is told */
    public function propose(Person $requester, Assignment $given, Assignment $taken): string
    {
        if ($given->getPerson() !== $requester || !\in_array($taken, $this->options($given), true)) {
            return $this->outgoing->to($requester, 'This exchange is no longer possible: the services have changed in the meantime.');
        }
        if (null !== $this->pendingFor($given)) {
            return $this->outgoing->to($requester, 'An exchange is already offered for this service: wait for the answer, or cancel it.');
        }
        $proposal = new SwapProposal($given, $taken, $this->clock->now());
        $this->em->persist($proposal);
        $colleague = $proposal->getColleague();
        $names = [$colleague->getFirstName(), $requester->getFirstName()];
        $parameters = fn (string $language): array => [...$names, self::service($given, $language), self::service($taken, $language)];
        $message = (new SentMessage($colleague, $taken->getDate(), $this->templates->fill('echange', $parameters('fr')), $this->clock->now()))
            ->forSubject(SentMessage::SUBJECT_SWAP);
        try {
            // The button opens the colleague's services page, where the offer waits.
            $this->messenger->send($message, 'echange', $parameters, $this->links->token($colleague));
        } catch (SendRefused $e) {
            $message->failed($e->getMessage());
            $this->em->persist($message);
            $proposal->end(SwapProposal::CANCELLED, $this->clock->now());
            $this->em->flush();

            return $this->outgoing->to($requester, '%name% could not be told: the exchange is not offered. Ask your coordinator.', ['%name%' => $colleague->getFirstName()]);
        }
        $this->em->persist($message);
        $this->em->flush();

        return $this->outgoing->to($requester, 'Exchange offered to %name%: you will get their answer here and by message.', ['%name%' => $colleague->getFirstName()]);
    }

    /** @return string what the colleague is told */
    public function accept(Person $colleague, SwapProposal $proposal): string
    {
        $now = $this->clock->now();
        if ($proposal->getColleague() !== $colleague || !$proposal->isPending()) {
            return $this->outgoing->to($colleague, 'This exchange is no longer waiting for your answer.');
        }
        if (!$proposal->stillHolds() || !$this->isOpen($proposal->getGiven()) || !$this->isOpen($proposal->getTaken())) {
            $proposal->end(SwapProposal::CANCELLED, $now);
            $this->em->flush();

            return $this->outgoing->to($colleague, 'This exchange is no longer possible: the services have changed in the meantime.');
        }
        $given = $proposal->getGiven();
        $taken = $proposal->getTaken();
        $requester = $proposal->getRequester();
        try {
            // Accepted by the colleague: the change is theirs.
            $written = $this->history->during(\App\Planning\History\Channel::Swap, $colleague->getName(), fn () => $this->synchronizer->replace($given, $colleague, Status::Confirmed)
                && $this->synchronizer->replace($taken, $requester, Status::Confirmed));
        } catch (\Throwable $e) {
            $this->logger->warning('Exchange not written: {error}', ['error' => $e->getMessage()]);
            $written = false;
        }
        $values = [
            '%a%' => $requester->getFirstName(), '%b%' => $colleague->getFirstName(),
            '%first%' => Alerts::day($given->getDate()->format('Y-m-d')), '%first_duty%' => mb_strtolower($given->getDuty()->getLabel()),
            '%second%' => Alerts::day($taken->getDate()->format('Y-m-d')), '%second_duty%' => mb_strtolower($taken->getDuty()->getLabel()),
        ];
        if (!$written) {
            $proposal->end(SwapProposal::CANCELLED, $now);
            $this->alerts->add($given->getQuarter(), '%a% and %b% agreed to exchange their services (%first%, %first_duty% against %second%, %second_duty%), but the Google Sheet could not be changed. Do it by hand.', $values, $given->getDuty());
            $this->em->flush();

            return $this->outgoing->to($colleague, 'Thank you! The schedule could not be changed automatically: a coordinator will take care of it.');
        }
        $proposal->end(SwapProposal::ACCEPTED, $now);
        $this->alerts->add($given->getQuarter(), '%a% and %b% exchanged their services: %b% takes %first% (%first_duty%), %a% takes %second% (%second_duty%).', $values, $given->getDuty());
        if ($taken->getDuty() !== $given->getDuty()) {
            $this->alerts->add($taken->getQuarter(), '%a% and %b% exchanged their services: %b% takes %first% (%first_duty%), %a% takes %second% (%second_duty%).', $values, $taken->getDuty());
        }
        $this->em->flush();
        $this->messenger->write($requester, $this->outgoing->to($requester, '%name% accepted the exchange: you are now on the schedule on %date%.', [
            '%name%' => $colleague->getFirstName(), '%date%' => self::service($taken, InLanguage::of($requester)),
        ]));

        return $this->outgoing->to($colleague, 'Thank you! Exchange done: you are now on the schedule on %date%.', ['%date%' => self::service($given, InLanguage::of($colleague))]);
    }

    /** @return string what the colleague is told */
    public function refuse(Person $colleague, SwapProposal $proposal): string
    {
        if ($proposal->getColleague() !== $colleague || !$proposal->isPending()) {
            return $this->outgoing->to($colleague, 'This exchange is no longer waiting for your answer.');
        }
        $proposal->end(SwapProposal::REFUSED, $this->clock->now());
        $this->em->flush();
        $requester = $proposal->getRequester();
        $this->messenger->write($requester, $this->outgoing->to($requester, '%name% cannot exchange this time. Your service on %date% stays yours.', [
            '%name%' => $colleague->getFirstName(), '%date%' => self::service($proposal->getGiven(), InLanguage::of($requester)),
        ]));

        return $this->outgoing->to($colleague, 'Noted, thank you for answering.');
    }

    /** @return string what the requester is told */
    public function cancel(Person $requester, SwapProposal $proposal): string
    {
        if ($proposal->getRequester() === $requester && $proposal->isPending()) {
            $proposal->end(SwapProposal::CANCELLED, $this->clock->now());
            $this->em->flush();
        }

        return $this->outgoing->to($requester, 'Exchange cancelled.');
    }

    /**
     * The offers a person made or received that still wait for an answer; those no longer possible
     * are closed on the way.
     *
     * @return array{received: list<SwapProposal>, made: list<SwapProposal>}
     */
    public function pending(Person $person): array
    {
        $result = ['received' => [], 'made' => []];
        foreach ($this->em->getRepository(SwapProposal::class)->findBy(['state' => SwapProposal::PENDING], ['id' => 'ASC']) as $proposal) {
            if ($proposal->getColleague() !== $person && $proposal->getRequester() !== $person) {
                continue;
            }
            if (!$proposal->stillHolds() || !$this->isOpen($proposal->getGiven()) || !$this->isOpen($proposal->getTaken())) {
                $proposal->end(SwapProposal::CANCELLED, $this->clock->now());
                continue;
            }
            $result[$proposal->getColleague() === $person ? 'received' : 'made'][] = $proposal;
        }
        $this->em->flush();

        return $result;
    }

    public function pendingFor(Assignment $given): ?SwapProposal
    {
        return $this->em->getRepository(SwapProposal::class)->findOneBy(['given' => $given, 'state' => SwapProposal::PENDING]);
    }

    /** "samedi 9 janv. (sonorisation)", in a language. */
    public static function service(Assignment $a, string $language): string
    {
        return sprintf('%s (%s)', MessageLanguage::day($a->getDate()->format('Y-m-d'), $language), mb_strtolower($a->getDuty()->getLabel()));
    }

    /** Not past, not given up. */
    private function isOpen(Assignment $a): bool
    {
        return $a->getDate()->format('Y-m-d') >= $this->today() && Status::Refused !== $a->getStatus() && !$a->isNote();
    }

    /** @return list<Assignment> the services to come, with a person */
    private function upcoming(): array
    {
        return array_values(array_filter(
            $this->em->getRepository(Assignment::class)->createQueryBuilder('a')
                ->where('a.date >= :today')->setParameter('today', new \DateTimeImmutable($this->today()))
                ->orderBy('a.date', 'ASC')->getQuery()->getResult(),
            fn (Assignment $a) => null !== $a->getPerson() && $this->isOpen($a),
        ));
    }

    /** @return array<int, array<string, true>> person => days they are already on the schedule */
    private function busyDays(): array
    {
        $busy = [];
        foreach ($this->upcoming() as $a) {
            $busy[(int) $a->getPerson()?->getId()][$a->getDate()->format('Y-m-d')] = true;
        }

        return $busy;
    }

    private function today(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d');
    }
}
