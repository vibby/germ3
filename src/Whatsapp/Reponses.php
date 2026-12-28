<?php

namespace App\Whatsapp;

use App\Entity\Affectation;
use App\Entity\Alerte;
use App\Entity\MessageRecu;
use App\Entity\MessageWhatsapp;
use App\Planning\Grille\Texte;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Repository\AffectationRepository;
use App\Repository\MessageRecuRepository;
use App\Repository\MessageWhatsappRepository;
use App\Repository\PersonneRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Comprend les réponses aux rappels : confirmation ou désistement.
 *
 * Seuls les boutons et quelques réponses courtes sont reconnus. Au moindre
 * doute, le message reste à lire par le responsable. Le Sheet n'est pas modifié.
 * Un désistement lance une demande de remplacement (voir Remplacements).
 */
final class Reponses
{
    /** Boutons « réponse rapide » du modèle de rappel. */
    public const BOUTON_OUI = 'Je confirme';
    public const BOUTON_NON = 'Je ne peux pas';

    /** Message entier, sans accents ni ponctuation. */
    private const OUI = ['JE CONFIRME', 'OUI', 'OUI JE CONFIRME', 'OK', 'D ACCORD'];
    private const NON = ['JE NE PEUX PAS', 'JE PEUX PAS', 'NON', 'NON JE NE PEUX PAS'];

    public function __construct(
        private readonly MessageRecuRepository $recus,
        private readonly MessageWhatsappRepository $envoyes,
        private readonly AffectationRepository $affectations,
        private readonly PersonneRepository $personnes,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly Remplacements $remplacements,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * À appeler avant d'enregistrer le message.
     *
     * @param bool             $cite   le message répond à un message précis
     * @param ?MessageWhatsapp $rappel ce message, si c'est un de nos rappels
     */
    public function traiter(MessageRecu $message, bool $cite, ?MessageWhatsapp $rappel): void
    {
        $reponse = self::comprendre($message->getTexte());
        $personne = $message->getPersonne();
        if (null === $reponse || null === $personne || ($cite && null === $rappel)) {
            return;
        }
        $aujourdhui = new \DateTimeImmutable($this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
        $jour = $rappel?->getDate() ?? $this->seulJourRappele($message, $aujourdhui);
        if (null === $jour || $jour < $aujourdhui) {
            return;
        }
        $places = $this->affectations->findBy(['personne' => $personne, 'date' => $jour]);
        $precedente = $this->recus->derniereReponse($personne, $jour);
        // Un « ok » isolé après une première réponse peut parler d'autre chose.
        if ([] === $places || (null !== $precedente && !$cite && Statut::Confirme === $reponse)) {
            return;
        }

        $message->comprendre($reponse, $jour);
        // Meta peut livrer dans le désordre : la réponse écrite en dernier l'emporte.
        if (null === $precedente || $precedente->getEnvoyeLe() <= $message->getEnvoyeLe()) {
            $this->appliquer($places, $reponse);
        }
    }

    private static function comprendre(string $texte): ?Statut
    {
        $texte = trim((string) preg_replace('/[^\p{L}\p{N}\[\]]+/u', ' ', Texte::cle($texte)));

        return match (true) {
            \in_array($texte, self::OUI, true) => Statut::Confirme,
            \in_array($texte, self::NON, true) => Statut::Refuse,
            default => null,
        };
    }

    /** Sans rappel cité, il faut un seul samedi possible et un numéro qui n'est pas partagé. */
    private function seulJourRappele(MessageRecu $message, \DateTimeImmutable $aujourdhui): ?\DateTimeImmutable
    {
        $numero = $message->getNumero() ?? $message->getPersonne()->getTelephone();
        if (null !== $numero && $this->personnes->count(['telephone' => $numero]) > 1) {
            return null;
        }
        $jours = $this->envoyes->joursRappeles($message->getPersonne(), $aujourdhui);

        return 1 === \count($jours) ? $jours[0] : null;
    }

    /** @param non-empty-list<Affectation> $places de la même personne, le même jour */
    private function appliquer(array $places, Statut $reponse): void
    {
        $postes = $changees = [];
        $etaitDesistee = false;
        foreach ($places as $place) {
            if ($reponse === $place->getStatut()) {
                continue;
            }
            $etaitDesistee = $etaitDesistee || Statut::Refuse === $place->getStatut();
            $place->setStatut($reponse);
            $postes[] = mb_strtolower($place->getPoste()->getLibelle());
            $changees[] = $place;
        }
        if ([] === $postes || (Statut::Confirme === $reponse && !$etaitDesistee)) {
            return;
        }
        $joints = 0;
        if (Statut::Refuse === $reponse) {
            foreach ($changees as $place) {
                try {
                    $joints += $this->remplacements->demander($place);
                } catch (\Throwable $e) {
                    // La réception du message ne doit pas échouer.
                    $this->logger->warning('Demande de remplacement non envoyée : {erreur}', ['erreur' => $e->getMessage()]);
                }
            }
        }
        $this->em->persist(new Alerte($places[0]->getTrimestre(), sprintf(
            match (true) {
                Statut::Refuse !== $reponse => 'Le %s, %s : %s est finalement disponible.',
                $joints > 0 => 'Le %s, %s : %s ne peut pas venir. La place est proposée par WhatsApp à '.$joints.' personne(s) disponible(s).',
                default => 'Le %s, %s : %s ne peut pas venir, et personne de disponible n’a pu être prévenu. Trouvez un remplaçant et corrigez le Google Sheet.',
            },
            Synchroniseur::dateLisible($places[0]->getDate()->format('Y-m-d')),
            implode(' et ', array_unique($postes)),
            mb_convert_case($places[0]->getPersonne()->getNom(), \MB_CASE_TITLE),
        )));
    }
}
