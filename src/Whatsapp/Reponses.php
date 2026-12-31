<?php

namespace App\Whatsapp;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Planning\Disponibilites\Disponibilites;
use App\Planning\Grille\Texte;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\PeriodeTrimestre;
use Doctrine\DBAL\Types\Types;
use App\Repository\AssignmentRepository;
use App\Repository\ReceivedMessageRepository;
use App\Repository\SentMessageRepository;
use App\Repository\PersonRepository;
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
    public const BOUTON_NON = 'Je ne suis plus disponible';

    /** Message entier, sans accents ni ponctuation. */
    private const OUI = ['JE CONFIRME', 'OUI', 'OUI JE CONFIRME', 'OK', 'D ACCORD'];
    /** Réponses au message des services du trimestre. */
    private const TOUT_EST_BON = ['TOUT EST BON', 'C EST BON', 'OUI', 'OK', 'D ACCORD', 'JE CONFIRME', 'PARFAIT', 'MERCI'];

    private const NON = ['JE NE SUIS PLUS DISPONIBLE', 'JE NE SUIS PAS DISPONIBLE', 'PLUS DISPONIBLE', 'JE NE PEUX PAS', 'JE PEUX PAS', 'NON', 'NON JE NE PEUX PAS'];

    public function __construct(
        private readonly \App\Repository\ReceivedMessageRepository $recus,
        private readonly \App\Repository\SentMessageRepository $envoyes,
        private readonly \App\Repository\AssignmentRepository $affectations,
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly Remplacements $remplacements,
        private readonly LoggerInterface $logger,
        private readonly Disponibilites $disponibilites,
    ) {
    }

    /**
     * À appeler avant d'enregistrer le message.
     *
     * @param bool             $cite   le message répond à un message précis
     * @param ?\App\Entity\SentMessage $rappel ce message, si c'est un de nos rappels
     */
    public function traiter(\App\Entity\ReceivedMessage $message, bool $cite, ?\App\Entity\SentMessage $rappel): void
    {
        $reponse = self::comprendre($message->getText());
        $personne = $message->getPerson();
        if (null === $reponse || null === $personne || ($cite && null === $rappel)) {
            return;
        }
        $aujourdhui = new \DateTimeImmutable($this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
        $jour = $rappel?->getDate() ?? $this->seulJourRappele($message, $aujourdhui);
        if (null === $jour || $jour < $aujourdhui) {
            return;
        }
        $places = $this->affectations->findBy(['person' => $personne, 'date' => $jour]);
        $precedente = $this->recus->derniereReponse($personne, $jour);
        // Un « ok » isolé après une première réponse peut parler d'autre chose.
        if ([] === $places || (null !== $precedente && !$cite && Statut::Confirme === $reponse)) {
            return;
        }

        $message->understand($reponse, $jour);
        // Meta peut livrer dans le désordre : la réponse écrite en dernier l'emporte.
        if (null === $precedente || $precedente->getSentAt() <= $message->getSentAt()) {
            $this->appliquer($places, $reponse);
        }
    }

    /**
     * « Tout est bon », en réponse au message des services du trimestre : toutes
     * les places à venir de la personne, ce trimestre, sont confirmées. Un autre
     * texte reste à lire par le responsable.
     */
    public function toutEstBon(\App\Entity\ReceivedMessage $message, \App\Entity\SentMessage $envoi): void
    {
        $texte = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Texte::cle($message->getText())));
        if (!\in_array($texte, self::TOUT_EST_BON, true)) {
            return;
        }
        $places = $this->confirmerLeTrimestre($envoi);
        if ([] !== $places) {
            $message->understand(Statut::Confirme, $places[0]->getDate());
        }
    }

    /**
     * Confirme les places à venir, encore planifiées, du trimestre de ce message des services.
     *
     * @return list<\App\Entity\Assignment> les places confirmées, par date
     */
    public function confirmerLeTrimestre(\App\Entity\SentMessage $envoi): array
    {
        $aujourdhui = new \DateTimeImmutable($this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
        $periode = PeriodeTrimestre::contenant($envoi->getDate()->format('Y-m-d'));
        $places = $this->affectations->createQueryBuilder('a')
            ->where('a.person = :personne AND a.date >= :debut AND a.date < :fin AND a.status = :planifie')
            ->setParameter('personne', $envoi->getPerson())
            ->setParameter('debut', max($aujourdhui, $periode->debut()), Types::DATE_IMMUTABLE)
            ->setParameter('fin', $periode->suivant()->debut(), Types::DATE_IMMUTABLE)
            ->setParameter('planifie', Statut::Planifie)
            ->orderBy('a.date')
            ->getQuery()->getResult();
        foreach ($places as $place) {
            $place->setStatus(Statut::Confirme);
        }

        return $places;
    }

    /**
     * Après une nouvelle réponse sur la page des disponibilités : un samedi à venir où
     * la personne est placée mais plus disponible vaut désistement.
     *
     * @return int nombre de jours libérés
     */
    public function desisterLesIndisponibles(\App\Entity\Person $personne, PeriodeTrimestre $periode): int
    {
        $aujourdhui = new \DateTimeImmutable($this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
        $parJour = [];
        foreach ($this->affectations->findBy(['person' => $personne]) as $place) {
            $date = $place->getDate()->format('Y-m-d');
            if ($place->getDate() >= $aujourdhui && Statut::Refuse !== $place->getStatus()
                && PeriodeTrimestre::contenant($place->getDuty()->saturdayOf($date))->code() === $periode->code()
                && !$this->disponibilites->estDisponible($personne, $place->getDuty()->saturdayOf($date))) {
                $parJour[$date][] = $place;
            }
        }
        ksort($parJour);
        foreach ($parJour as $places) {
            $this->appliquer($places, Statut::Refuse);
        }
        $this->em->flush();

        return \count($parJour);
    }

    /** Une réponse courte (oui, non, tout est bon…), même si elle n'a rien changé : ce n'est pas un message à qui répondre. */
    public static function estUneReponseCourte(string $texte): bool
    {
        $cle = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Texte::cle($texte)));

        return null !== self::comprendre($texte) || \in_array($cle, self::TOUT_EST_BON, true);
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
    private function seulJourRappele(\App\Entity\ReceivedMessage $message, \DateTimeImmutable $aujourdhui): ?\DateTimeImmutable
    {
        $numero = $message->getPhone() ?? $message->getPerson()->getPhone();
        if (null !== $numero && $this->personnes->count(['phone' => $numero]) > 1) {
            return null;
        }
        $jours = $this->envoyes->joursRappeles($message->getPerson(), $aujourdhui);

        return 1 === \count($jours) ? $jours[0] : null;
    }

    /**
     * Confirmation ou désistement. Un désistement libère la place, prévient le
     * responsable et demande un remplaçant. Le flush est à faire par l'appelant.
     *
     * @param non-empty-list<\App\Entity\Assignment> $places de la même personne, le même jour
     */
    public function appliquer(array $places, Statut $reponse): void
    {
        $postes = $changees = [];
        $etaitDesistee = false;
        foreach ($places as $place) {
            if ($reponse === $place->getStatus()) {
                continue;
            }
            $etaitDesistee = $etaitDesistee || Statut::Refuse === $place->getStatus();
            $place->setStatus($reponse);
            $postes[] = mb_strtolower($place->getDuty()->getLabel());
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
        $this->em->persist(new \App\Entity\Alert($places[0]->getQuarter(), sprintf(
            match (true) {
                Statut::Refuse !== $reponse => 'Le %s, %s : %s est finalement disponible.',
                $joints > 0 => 'Le %s, %s : %s ne peut pas venir. La place est proposée par WhatsApp à '.$joints.' personne(s) disponible(s).',
                default => 'Le %s, %s : %s ne peut pas venir, et personne de disponible n’a pu être prévenu. Trouvez un remplaçant et corrigez le Google Sheet.',
            },
            Synchroniseur::dateLisible($places[0]->getDate()->format('Y-m-d')),
            implode(' et ', array_unique($postes)),
            $places[0]->getPerson()->getFirstName(),
        ), $places[0]->getDuty()));
    }
}
