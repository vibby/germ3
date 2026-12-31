<?php

namespace App\Whatsapp;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\ReplacementRequest;
use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Messagerie\Messagerie;
use App\Messagerie\Modeles\Modeles;
use App\Messagerie\Reponse;
use App\Planning\Disponibilites\Disponibilites;
use App\Planning\Grille\Texte;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Repository\AssignmentRepository;
use App\Repository\ReplacementRequestRepository;
use App\Repository\SentMessageRepository;
use App\Repository\PersonRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Après un désistement, propose la place (WhatsApp ou e-mail) à toutes les personnes
 * qui ont le poste, sont disponibles ce samedi et n'y sont pas déjà de service.
 * La première qui accepte prend la place, dans la base et dans le Google Sheet.
 */
final class Remplacements
{
    /** Modèle à faire approuver par Meta (Paramètres › WhatsApp). */
    public const MODELE = 'demande_remplacement';
    public const TEXTE = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. {{2}} ne peut plus être au poste {{3}} le {{4}}. Peux-tu le remplacer ?';
    public const EXEMPLE = ['Camille', 'Noah', 'sonorisation', 'samedi 2 janv'];
    public const BOUTON_OUI = 'Je le remplace';
    public const BOUTON_NON = 'Pas cette fois';

    /** Message entier, sans accents ni ponctuation. */
    private const OUI = ['JE LE REMPLACE', 'JE LA REMPLACE', 'OUI', 'OK', 'D ACCORD', 'JE PEUX'];
    private const NON = ['PAS CETTE FOIS', 'NON', 'JE NE PEUX PAS', 'JE PEUX PAS'];

    /** Délai laissé aux volontaires, au plus. */
    private const DELAI = '+48 hours';

    public function __construct(
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly \App\Repository\AssignmentRepository $affectations,
        private readonly \App\Repository\ReplacementRequestRepository $demandes,
        private readonly \App\Repository\SentMessageRepository $envoyes,
        private readonly Disponibilites $disponibilites,
        private readonly Synchroniseur $synchroniseur,
        private readonly Messagerie $messagerie,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly LoggerInterface $logger,
        private readonly Modeles $modeles,
    ) {
    }

    /**
     * Qui peut remplacer : le poste et son lieu, disponible cette semaine (sans réponse : oui),
     * pas déjà de service ce jour-là, et joignable par son canal.
     *
     * @return list<\App\Entity\Person>
     */
    public function candidats(\App\Entity\Assignment $place): array
    {
        $date = $place->getDate()->format('Y-m-d');
        $occupes = [];
        foreach ($this->affectations->findBy(['date' => $place->getDate()]) as $autre) {
            if (null !== $autre->getPerson()) {
                $occupes[$autre->getPerson()->getId()] = true;
            }
        }

        return array_values(array_filter(
            $this->personnes->findBy([], ['name' => 'ASC']),
            fn (\App\Entity\Person $p) => $p->canHold($place->getDuty())
                && !isset($occupes[$p->getId()])
                && null === $this->messagerie->empechement($p)
                && $this->disponibilites->estDisponible($p, $place->getDuty()->saturdayOf($date)),
        ));
    }

    /**
     * Envoie la demande aux candidats.
     *
     * @return int nombre de personnes jointes ; 0 : pas de demande (pas de candidat, samedi passé)
     */
    public function demander(\App\Entity\Assignment $place): int
    {
        $maintenant = $this->horloge->now();
        if ($place->getDate()->format('Y-m-d') < $maintenant->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d')
            || null !== $this->demandes->enCoursPour($place)) {
            return 0;
        }
        $candidats = $this->candidats($place);
        if ([] === $candidats) {
            return 0;
        }

        $demande = new \App\Entity\ReplacementRequest($place, $place->getPerson(), $maintenant, $this->echeance($place, $maintenant));
        $this->em->persist($demande);
        $this->em->flush();

        $joints = 0;
        foreach ($candidats as $candidat) {
            $parametres = [
                self::prenom($candidat),
                null === $place->getPerson() ? $place->getNameInSheet() : self::prenom($place->getPerson()),
                self::poste($place),
                // Le modèle met un point après la date : « janv. » le donne déjà.
                rtrim(Synchroniseur::dateLisible($place->getDate()->format('Y-m-d')), '.'),
            ];
            $message = (new \App\Entity\SentMessage($candidat, $place->getDate(), $this->modeles->remplir('remplacement', $parametres)))
                ->forRequest($demande);
            try {
                $this->messagerie->envoyer($message, self::MODELE, $parametres, null, [Reponse::REMPLACE]);
                ++$joints;
            } catch (EnvoiRefuse $e) {
                $message->failed($e->getMessage());
            }
            $this->em->persist($message);
            $this->em->flush();
        }
        if (0 === $joints) {
            $demande->end(\App\Entity\ReplacementRequest::CANCELLED, $maintenant);
            $this->em->flush();
        }

        return $joints;
    }

    /** Réponse à une demande : bouton « Je le remplace » ou « Pas cette fois ». */
    public function repondre(\App\Entity\ReceivedMessage $recu, \App\Entity\SentMessage $envoye): void
    {
        if ($this->accepte($recu->getText())) {
            $this->accepter($envoye, 'réponse WhatsApp', true);
        }
    }

    /**
     * La personne qui a reçu cette demande prend la place, si elle est encore libre.
     *
     * @param string $par               « réponse par e-mail »… pour l'alerte
     * @param bool   $ecrireLaReponse   envoyer aussi la réponse par message ; sinon, l'appelant l'affiche
     *
     * @return string ce qui lui est répondu
     */
    public function accepter(\App\Entity\SentMessage $envoye, string $par, bool $ecrireLaReponse = false): string
    {
        $repondre = fn (string $texte): string => $ecrireLaReponse ? $this->ecrire($envoye->getPerson(), $texte) : $texte;
        $demande = $envoye->getRequest();
        $personne = $envoye->getPerson();
        if (null === $demande) {
            return '';
        }
        $place = $demande->getAssignment();
        $date = Synchroniseur::dateLisible($place->getDate()->format('Y-m-d'));
        $maintenant = $this->horloge->now();

        if (!$demande->isOpen()) {
            return $repondre(sprintf('Merci %s ! La place du %s est déjà prise.', self::prenom($personne), $date));
        }
        // Le responsable a pu corriger le Sheet entre-temps.
        if ($place->getPerson() !== $demande->getAbsentee()) {
            $demande->end(\App\Entity\ReplacementRequest::CANCELLED, $maintenant);
            $this->em->flush();
            return $repondre(sprintf('Merci %s ! Un responsable a déjà trouvé quelqu’un pour le %s.', self::prenom($personne), $date));
        }
        if ([] !== $this->affectations->findBy(['date' => $place->getDate(), 'person' => $personne])) {
            return $repondre(sprintf('Merci %s ! Tu es déjà au planning le %s, un responsable va voir.', self::prenom($personne), $date));
        }

        try {
            $ecrit = $this->synchroniseur->remplacer($place, $personne, Statut::Confirme);
        } catch (\Throwable $e) {
            $this->logger->warning('Remplacement non écrit : {erreur}', ['erreur' => $e->getMessage()]);
            $ecrit = false;
            $this->em->persist(new \App\Entity\Alert($place->getQuarter(), sprintf('Le %s, %s : %s veut remplacer %s, mais le Google Sheet n’a pas pu être modifié (%s). Faites-le à la main.',
                $date, mb_strtolower($place->getDuty()->getLabel()), self::prenom($personne), $this->nomAbsent($demande), $e->getMessage()), $place->getDuty()));
        }
        if (!$ecrit) {
            $demande->end(\App\Entity\ReplacementRequest::CANCELLED, $maintenant);
            $this->em->flush();
            return $repondre(sprintf('Merci %s ! Un responsable va revenir vers toi pour le %s.', self::prenom($personne), $date));
        }

        $demande->fill($personne, $maintenant);
        $this->em->persist(new \App\Entity\Alert($place->getQuarter(), sprintf('Le %s, %s : %s remplace %s (%s).',
            $date, mb_strtolower($place->getDuty()->getLabel()), self::prenom($personne), $this->nomAbsent($demande), $par), $place->getDuty()));
        $this->em->flush();

        $merci = $repondre(sprintf('Merci %s ! C’est noté : le %s, tu es au poste %s.', self::prenom($personne), $date, self::poste($place)));
        foreach ($this->envoyes->findBy(['request' => $demande]) as $autre) {
            if ($autre->getPerson() !== $personne && null !== $autre->getExternalId()) {
                $this->ecrire($autre->getPerson(), sprintf('C’est réglé pour le %s, quelqu’un a pris la place. Merci %s !', $date, self::prenom($autre->getPerson())));
            }
        }

        return $merci;
    }

    /**
     * Demandes sans volontaire à l'échéance : le responsable est prévenu.
     *
     * @return int nombre de demandes closes
     */
    public function cloreLesEchues(): int
    {
        $maintenant = $this->horloge->now();
        $closes = 0;
        foreach ($this->demandes->echues($maintenant) as $demande) {
            $place = $demande->getAssignment();
            $demande->end(\App\Entity\ReplacementRequest::UNANSWERED, $maintenant);
            $this->em->persist(new \App\Entity\Alert($place->getQuarter(), sprintf('Le %s, %s : personne n’a accepté de remplacer %s. Trouvez un remplaçant et corrigez le Google Sheet.',
                Synchroniseur::dateLisible($place->getDate()->format('Y-m-d')), mb_strtolower($place->getDuty()->getLabel()), $this->nomAbsent($demande)), $place->getDuty()));
            ++$closes;
        }
        $this->em->flush();

        return $closes;
    }

    /** La réponse accepte-t-elle ? « Pas cette fois » ou un autre texte : non. */
    private function accepte(string $texte): bool
    {
        $texte = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Texte::cle($texte)));

        return \in_array($texte, self::OUI, true) && !\in_array($texte, self::NON, true);
    }

    /** 48 heures au plus, et au plus tard la veille du samedi à 20 h. */
    private function echeance(\App\Entity\Assignment $place, \DateTimeImmutable $maintenant): \DateTimeImmutable
    {
        $veille = new \DateTimeImmutable($place->getDate()->format('Y-m-d').' 20:00', new \DateTimeZone('Europe/Paris'));
        $echeance = min($maintenant->modify(self::DELAI), $veille->modify('-1 day'));

        // Désistement de dernière minute : quelques heures quand même.
        return $echeance > $maintenant ? $echeance : $maintenant->modify('+3 hours');
    }

    /** Par WhatsApp, possible seulement dans les 24 h qui suivent un message de la personne. Un refus est ignoré. */
    private function ecrire(\App\Entity\Person $personne, string $texte): string
    {
        $this->messagerie->ecrire($personne, $texte);

        return $texte;
    }

    private function nomAbsent(\App\Entity\ReplacementRequest $demande): string
    {
        return null === $demande->getAbsentee() ? $demande->getAssignment()->getNameInSheet() : self::prenom($demande->getAbsentee());
    }

    private static function prenom(\App\Entity\Person $personne): string
    {
        return $personne->getFirstName();
    }

    /** « sonorisation » : les postes sont libres, on évite l'article. */
    private static function poste(\App\Entity\Assignment $place): string
    {
        return mb_strtolower($place->getDuty()->getLabel());
    }
}
