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
    public function isPast(\App\Entity\SentMessage $message, string $reponse): bool
    {
        $aujourdhui = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));

        return Reply::ALL_GOOD !== $reponse && $message->getDate() < $aujourdhui;
    }

    /**
     * Le flush est à faire par l'appelant.
     *
     * @param string $canal Personne::CANAL_EMAIL (lien d'un e-mail) ou CANAL_TELEGRAM (bouton)
     *
     * @return string le mot de remerciement, à montrer à la personne
     */
    public function apply(\App\Entity\SentMessage $message, string $reponse, string $canal): string
    {
        // Gardée comme un message de la personne : elle se lit dans Messages et dans sa fiche.
        $recu = \App\Entity\ReceivedMessage::buttonReply($canal, $message->getPerson(), Reply::label($reponse), $this->clock->now());
        if (Reply::REPLACES !== $reponse) {
            $recu->understand(Reply::NO_LONGER_AVAILABLE === $reponse ? Status::Refused : Status::Confirmed, $message->getDate());
        }
        $this->em->persist($recu);
        $par = \App\Entity\Person::CHANNEL_TELEGRAM === $canal ? 'réponse Telegram' : 'réponse par e-mail';

        if (Reply::REPLACES === $reponse) {
            return $this->replacements->accept($message, $par);
        }
        if (Reply::ALL_GOOD === $reponse) {
            $places = $this->replies->confirmQuarter($message);

            return [] === $places ? 'Merci ! Il n’y avait rien de plus à confirmer.' : sprintf('Merci ! %d service(s) confirmé(s).', \count($places));
        }
        $places = $this->assignments->findBy(['person' => $message->getPerson(), 'date' => $message->getDate()]);
        if ([] === $places) {
            return 'Tu n’es plus au planning ce jour-là. Merci quand même !';
        }
        $statut = Reply::CONFIRMED === $reponse ? Status::Confirmed : Status::Refused;
        $this->replies->apply($places, $statut);

        return Status::Confirmed === $statut
            ? 'Merci, c’est confirmé !'
            : 'C’est noté : ta place est libérée, et ton responsable est prévenu. Merci d’avoir prévenu.';
    }
}
