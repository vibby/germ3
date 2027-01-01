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
 * Applique une réponse donnée par un lien d'e-mail ou un bouton Telegram :
 * le message de départ est sûr, la réponse est l'une de celles qu'il propose.
 */
final class Responder
{
    public function __construct(
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly Replies $replies,
        private readonly Replacements $replacements,
        private readonly ClockInterface $clock,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return list<string> les réponses que ce message propose */
    public function possible(\App\Entity\SentMessage $message): array
    {
        return match (true) {
            null !== $message->getRequest() => [Reply::REPLACES],
            \App\Entity\SentMessage::SUBJECT_SERVICES === $message->getSubject() => [Reply::ALL_GOOD],
            $message->isReminder() => [Reply::CONFIRMED, Reply::NO_LONGER_AVAILABLE],
            default => [],
        };
    }

    /** Le samedi du message est passé : plus rien à répondre (sauf « tout est bon », qui vaut pour la suite). */
    public function isPast(\App\Entity\SentMessage $message, string $response): bool
    {
        $today = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));

        return Reply::ALL_GOOD !== $response && $message->getDate() < $today;
    }

    /**
     * Le flush est à faire par l'appelant.
     *
     * @param string $channel Personne::CANAL_EMAIL (lien d'un e-mail) ou CANAL_TELEGRAM (bouton)
     *
     * @return string le mot de remerciement, à montrer à la personne
     */
    public function apply(\App\Entity\SentMessage $message, string $response, string $channel): string
    {
        // Gardée comme un message de la personne : elle se lit dans Messages et dans sa fiche.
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

            return [] === $slots ? 'Merci ! Il n’y avait rien de plus à confirmer.' : sprintf('Merci ! %d service(s) confirmé(s).', \count($slots));
        }
        $slots = $this->assignments->findBy(['person' => $message->getPerson(), 'date' => $message->getDate()]);
        if ([] === $slots) {
            return 'Tu n’es plus au planning ce jour-là. Merci quand même !';
        }
        $status = Reply::CONFIRMED === $response ? Status::Confirmed : Status::Refused;
        $this->replies->apply($slots, $status);

        return Status::Confirmed === $status
            ? 'Merci, c’est confirmé !'
            : 'C’est noté : ta place est libérée, et ton responsable est prévenu. Merci d’avoir prévenu.';
    }
}
