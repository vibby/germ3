<?php

namespace App\Whatsapp;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\ReplacementRequest;
use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Messaging\Messenger;
use App\Messaging\Templates\Templates;
use App\Messaging\Reply;
use App\Planning\Availability\Availabilities;
use App\Planning\Grid\Text;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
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
final class Replacements
{
    /** Modèle à faire approuver par Meta (Paramètres › WhatsApp). */
    public const TEMPLATE = 'demande_remplacement';
    public const TEXT = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. {{2}} ne peut plus être au poste {{3}} le {{4}}. Peux-tu le remplacer ?';
    public const EXAMPLE = ['Camille', 'Noah', 'sonorisation', 'samedi 2 janv'];
    public const BUTTON_YES = 'Je le remplace';
    public const BUTTON_NO = 'Pas cette fois';

    /** Message entier, sans accents ni ponctuation. */
    private const YES = ['JE LE REMPLACE', 'JE LA REMPLACE', 'OUI', 'OK', 'D ACCORD', 'JE PEUX'];
    private const NO = ['PAS CETTE FOIS', 'NON', 'JE NE PEUX PAS', 'JE PEUX PAS'];

    /** Délai laissé aux volontaires, au plus. */
    private const DELAY = '+48 hours';

    public function __construct(
        private readonly \App\Repository\PersonRepository $people,
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly \App\Repository\ReplacementRequestRepository $requests,
        private readonly \App\Repository\SentMessageRepository $sent,
        private readonly Availabilities $availabilities,
        private readonly Synchronizer $synchronizer,
        private readonly Messenger $messenger,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly Templates $templates,
    ) {
    }

    /**
     * Qui peut remplacer : le poste et son lieu, disponible cette semaine (sans réponse : oui),
     * pas déjà de service ce jour-là, et joignable par son canal.
     *
     * @return list<\App\Entity\Person>
     */
    public function candidates(\App\Entity\Assignment $place): array
    {
        $date = $place->getDate()->format('Y-m-d');
        $occupes = [];
        foreach ($this->assignments->findBy(['date' => $place->getDate()]) as $autre) {
            if (null !== $autre->getPerson()) {
                $occupes[$autre->getPerson()->getId()] = true;
            }
        }

        return array_values(array_filter(
            $this->people->findBy([], ['name' => 'ASC']),
            fn (\App\Entity\Person $p) => $p->canHold($place->getDuty())
                && !isset($occupes[$p->getId()])
                && null === $this->messenger->obstacle($p)
                && $this->availabilities->isAvailable($p, $place->getDuty()->saturdayOf($date)),
        ));
    }

    /**
     * Envoie la demande aux candidats.
     *
     * @return int nombre de personnes jointes ; 0 : pas de demande (pas de candidat, samedi passé)
     */
    public function request(\App\Entity\Assignment $place): int
    {
        $maintenant = $this->clock->now();
        if ($place->getDate()->format('Y-m-d') < $maintenant->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d')
            || null !== $this->requests->enCoursPour($place)) {
            return 0;
        }
        $candidats = $this->candidates($place);
        if ([] === $candidats) {
            return 0;
        }

        $demande = new \App\Entity\ReplacementRequest($place, $place->getPerson(), $maintenant, $this->deadline($place, $maintenant));
        $this->em->persist($demande);
        $this->em->flush();

        $joints = 0;
        foreach ($candidats as $candidat) {
            $parametres = [
                self::firstName($candidat),
                null === $place->getPerson() ? $place->getNameInSheet() : self::firstName($place->getPerson()),
                self::duty($place),
                // Le modèle met un point après la date : « janv. » le donne déjà.
                rtrim(Synchronizer::readableDate($place->getDate()->format('Y-m-d')), '.'),
            ];
            $message = (new \App\Entity\SentMessage($candidat, $place->getDate(), $this->templates->fill('remplacement', $parametres)))
                ->forRequest($demande);
            try {
                $this->messenger->send($message, self::TEMPLATE, $parametres, null, [Reply::REPLACES]);
                ++$joints;
            } catch (SendRefused $e) {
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
    public function answer(\App\Entity\ReceivedMessage $recu, \App\Entity\SentMessage $envoye): void
    {
        if ($this->accepted($recu->getText())) {
            $this->accept($envoye, 'réponse WhatsApp', true);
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
    public function accept(\App\Entity\SentMessage $envoye, string $par, bool $ecrireLaReponse = false): string
    {
        $repondre = fn (string $texte): string => $ecrireLaReponse ? $this->write($envoye->getPerson(), $texte) : $texte;
        $demande = $envoye->getRequest();
        $personne = $envoye->getPerson();
        if (null === $demande) {
            return '';
        }
        $place = $demande->getAssignment();
        $date = Synchronizer::readableDate($place->getDate()->format('Y-m-d'));
        $maintenant = $this->clock->now();

        if (!$demande->isOpen()) {
            return $repondre(sprintf('Merci %s ! La place du %s est déjà prise.', self::firstName($personne), $date));
        }
        // Le responsable a pu corriger le Sheet entre-temps.
        if ($place->getPerson() !== $demande->getAbsentee()) {
            $demande->end(\App\Entity\ReplacementRequest::CANCELLED, $maintenant);
            $this->em->flush();
            return $repondre(sprintf('Merci %s ! Un responsable a déjà trouvé quelqu’un pour le %s.', self::firstName($personne), $date));
        }
        if ([] !== $this->assignments->findBy(['date' => $place->getDate(), 'person' => $personne])) {
            return $repondre(sprintf('Merci %s ! Tu es déjà au planning le %s, un responsable va voir.', self::firstName($personne), $date));
        }

        try {
            $ecrit = $this->synchronizer->replace($place, $personne, Status::Confirmed);
        } catch (\Throwable $e) {
            $this->logger->warning('Remplacement non écrit : {erreur}', ['erreur' => $e->getMessage()]);
            $ecrit = false;
            $this->em->persist(new \App\Entity\Alert($place->getQuarter(), sprintf('Le %s, %s : %s veut remplacer %s, mais le Google Sheet n’a pas pu être modifié (%s). Faites-le à la main.',
                $date, mb_strtolower($place->getDuty()->getLabel()), self::firstName($personne), $this->absenteeName($demande), $e->getMessage()), $place->getDuty()));
        }
        if (!$ecrit) {
            $demande->end(\App\Entity\ReplacementRequest::CANCELLED, $maintenant);
            $this->em->flush();
            return $repondre(sprintf('Merci %s ! Un responsable va revenir vers toi pour le %s.', self::firstName($personne), $date));
        }

        $demande->fill($personne, $maintenant);
        $this->em->persist(new \App\Entity\Alert($place->getQuarter(), sprintf('Le %s, %s : %s remplace %s (%s).',
            $date, mb_strtolower($place->getDuty()->getLabel()), self::firstName($personne), $this->absenteeName($demande), $par), $place->getDuty()));
        $this->em->flush();

        $merci = $repondre(sprintf('Merci %s ! C’est noté : le %s, tu es au poste %s.', self::firstName($personne), $date, self::duty($place)));
        foreach ($this->sent->findBy(['request' => $demande]) as $autre) {
            if ($autre->getPerson() !== $personne && null !== $autre->getExternalId()) {
                $this->write($autre->getPerson(), sprintf('C’est réglé pour le %s, quelqu’un a pris la place. Merci %s !', $date, self::firstName($autre->getPerson())));
            }
        }

        return $merci;
    }

    /**
     * Demandes sans volontaire à l'échéance : le responsable est prévenu.
     *
     * @return int nombre de demandes closes
     */
    public function closeExpired(): int
    {
        $maintenant = $this->clock->now();
        $closes = 0;
        foreach ($this->requests->echues($maintenant) as $demande) {
            $place = $demande->getAssignment();
            $demande->end(\App\Entity\ReplacementRequest::UNANSWERED, $maintenant);
            $this->em->persist(new \App\Entity\Alert($place->getQuarter(), sprintf('Le %s, %s : personne n’a accepté de remplacer %s. Trouvez un remplaçant et corrigez le Google Sheet.',
                Synchronizer::readableDate($place->getDate()->format('Y-m-d')), mb_strtolower($place->getDuty()->getLabel()), $this->absenteeName($demande)), $place->getDuty()));
            ++$closes;
        }
        $this->em->flush();

        return $closes;
    }

    /** La réponse accepte-t-elle ? « Pas cette fois » ou un autre texte : non. */
    private function accepted(string $texte): bool
    {
        $texte = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Text::key($texte)));

        return \in_array($texte, self::YES, true) && !\in_array($texte, self::NO, true);
    }

    /** 48 heures au plus, et au plus tard la veille du samedi à 20 h. */
    private function deadline(\App\Entity\Assignment $place, \DateTimeImmutable $maintenant): \DateTimeImmutable
    {
        $veille = new \DateTimeImmutable($place->getDate()->format('Y-m-d').' 20:00', new \DateTimeZone('Europe/Paris'));
        $echeance = min($maintenant->modify(self::DELAY), $veille->modify('-1 day'));

        // Désistement de dernière minute : quelques heures quand même.
        return $echeance > $maintenant ? $echeance : $maintenant->modify('+3 hours');
    }

    /** Par WhatsApp, possible seulement dans les 24 h qui suivent un message de la personne. Un refus est ignoré. */
    private function write(\App\Entity\Person $personne, string $texte): string
    {
        $this->messenger->write($personne, $texte);

        return $texte;
    }

    private function absenteeName(\App\Entity\ReplacementRequest $demande): string
    {
        return null === $demande->getAbsentee() ? $demande->getAssignment()->getNameInSheet() : self::firstName($demande->getAbsentee());
    }

    private static function firstName(\App\Entity\Person $personne): string
    {
        return $personne->getFirstName();
    }

    /** « sonorisation » : les postes sont libres, on évite l'article. */
    private static function duty(\App\Entity\Assignment $place): string
    {
        return mb_strtolower($place->getDuty()->getLabel());
    }
}
