<?php

namespace App\Messagerie;

use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use Doctrine\ORM\EntityManagerInterface;
use App\Planning\Statut;
use App\Repository\AssignmentRepository;
use App\Whatsapp\Remplacements;
use App\Whatsapp\Reponses;
use Psr\Clock\ClockInterface;

/**
 * Applique une réponse donnée par un lien d'e-mail ou un bouton Telegram :
 * le message de départ est sûr, la réponse est l'une de celles qu'il propose.
 */
final class Repondeur
{
    public function __construct(
        private readonly \App\Repository\AssignmentRepository $affectations,
        private readonly Reponses $reponses,
        private readonly Remplacements $remplacements,
        private readonly ClockInterface $horloge,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return list<string> les réponses que ce message propose */
    public function possibles(\App\Entity\SentMessage $message): array
    {
        return match (true) {
            null !== $message->getRequest() => [Reponse::REMPLACE],
            \App\Entity\SentMessage::SUBJECT_SERVICES === $message->getSubject() => [Reponse::TOUT_EST_BON],
            $message->isReminder() => [Reponse::CONFIRME, Reponse::PLUS_DISPONIBLE],
            default => [],
        };
    }

    /** Le samedi du message est passé : plus rien à répondre (sauf « tout est bon », qui vaut pour la suite). */
    public function estPasse(\App\Entity\SentMessage $message, string $reponse): bool
    {
        $aujourdhui = new \DateTimeImmutable($this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));

        return Reponse::TOUT_EST_BON !== $reponse && $message->getDate() < $aujourdhui;
    }

    /**
     * Le flush est à faire par l'appelant.
     *
     * @param string $canal Personne::CANAL_EMAIL (lien d'un e-mail) ou CANAL_TELEGRAM (bouton)
     *
     * @return string le mot de remerciement, à montrer à la personne
     */
    public function appliquer(\App\Entity\SentMessage $message, string $reponse, string $canal): string
    {
        // Gardée comme un message de la personne : elle se lit dans Messages et dans sa fiche.
        $recu = \App\Entity\ReceivedMessage::buttonReply($canal, $message->getPerson(), Reponse::libelle($reponse), $this->horloge->now());
        if (Reponse::REMPLACE !== $reponse) {
            $recu->understand(Reponse::PLUS_DISPONIBLE === $reponse ? Statut::Refuse : Statut::Confirme, $message->getDate());
        }
        $this->em->persist($recu);
        $par = \App\Entity\Person::CHANNEL_TELEGRAM === $canal ? 'réponse Telegram' : 'réponse par e-mail';

        if (Reponse::REMPLACE === $reponse) {
            return $this->remplacements->accepter($message, $par);
        }
        if (Reponse::TOUT_EST_BON === $reponse) {
            $places = $this->reponses->confirmerLeTrimestre($message);

            return [] === $places ? 'Merci ! Il n’y avait rien de plus à confirmer.' : sprintf('Merci ! %d service(s) confirmé(s).', \count($places));
        }
        $places = $this->affectations->findBy(['person' => $message->getPerson(), 'date' => $message->getDate()]);
        if ([] === $places) {
            return 'Tu n’es plus au planning ce jour-là. Merci quand même !';
        }
        $statut = Reponse::CONFIRME === $reponse ? Statut::Confirme : Statut::Refuse;
        $this->reponses->appliquer($places, $statut);

        return Statut::Confirme === $statut
            ? 'Merci, c’est confirmé !'
            : 'C’est noté : ta place est libérée, et ton responsable est prévenu. Merci d’avoir prévenu.';
    }
}
