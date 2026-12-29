<?php

namespace App\Messagerie;

use App\Entity\MessageWhatsapp;
use App\Planning\Statut;
use App\Repository\AffectationRepository;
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
        private readonly AffectationRepository $affectations,
        private readonly Reponses $reponses,
        private readonly Remplacements $remplacements,
        private readonly ClockInterface $horloge,
    ) {
    }

    /** @return list<string> les réponses que ce message propose */
    public function possibles(MessageWhatsapp $message): array
    {
        return match (true) {
            null !== $message->getDemande() => [Reponse::REMPLACE],
            MessageWhatsapp::SUJET_SERVICES === $message->getSujet() => [Reponse::TOUT_EST_BON],
            $message->estUnRappel() => [Reponse::CONFIRME, Reponse::PLUS_DISPONIBLE],
            default => [],
        };
    }

    /** Le samedi du message est passé : plus rien à répondre (sauf « tout est bon », qui vaut pour la suite). */
    public function estPasse(MessageWhatsapp $message, string $reponse): bool
    {
        $aujourdhui = new \DateTimeImmutable($this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));

        return Reponse::TOUT_EST_BON !== $reponse && $message->getDate() < $aujourdhui;
    }

    /**
     * Le flush est à faire par l'appelant.
     *
     * @param string $par « réponse par e-mail », « réponse Telegram »
     *
     * @return string le mot de remerciement, à montrer à la personne
     */
    public function appliquer(MessageWhatsapp $message, string $reponse, string $par): string
    {
        if (Reponse::REMPLACE === $reponse) {
            return $this->remplacements->accepter($message, $par);
        }
        if (Reponse::TOUT_EST_BON === $reponse) {
            $places = $this->reponses->confirmerLeTrimestre($message);

            return [] === $places ? 'Merci ! Il n’y avait rien de plus à confirmer.' : sprintf('Merci ! %d service(s) confirmé(s).', \count($places));
        }
        $places = $this->affectations->findBy(['personne' => $message->getPersonne(), 'date' => $message->getDate()]);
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
