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
    public function candidates(\App\Entity\Assignment $slot): array
    {
        $date = $slot->getDate()->format('Y-m-d');
        $busy = [];
        foreach ($this->assignments->findBy(['date' => $slot->getDate()]) as $other) {
            if (null !== $other->getPerson()) {
                $busy[$other->getPerson()->getId()] = true;
            }
        }

        return array_values(array_filter(
            $this->people->findBy([], ['name' => 'ASC']),
            fn (\App\Entity\Person $p) => $p->canHold($slot->getDuty())
                && !isset($busy[$p->getId()])
                && null === $this->messenger->obstacle($p)
                && $this->availabilities->isAvailable($p, $slot->getDuty()->saturdayOf($date)),
        ));
    }

    /**
     * Envoie la demande aux candidats.
     *
     * @return int nombre de personnes jointes ; 0 : pas de demande (pas de candidat, samedi passé)
     */
    public function request(\App\Entity\Assignment $slot): int
    {
        $now = $this->clock->now();
        if ($slot->getDate()->format('Y-m-d') < $now->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d')
            || null !== $this->requests->pendingFor($slot)) {
            return 0;
        }
        $candidates = $this->candidates($slot);
        if ([] === $candidates) {
            return 0;
        }

        $request = new \App\Entity\ReplacementRequest($slot, $slot->getPerson(), $now, $this->deadline($slot, $now));
        $this->em->persist($request);
        $this->em->flush();

        $reached = 0;
        foreach ($candidates as $candidate) {
            $parameters = [
                self::firstName($candidate),
                null === $slot->getPerson() ? $slot->getNameInSheet() : self::firstName($slot->getPerson()),
                self::duty($slot),
                // Le modèle met un point après la date : « janv. » le donne déjà.
                rtrim(Synchronizer::readableDate($slot->getDate()->format('Y-m-d')), '.'),
            ];
            $message = (new \App\Entity\SentMessage($candidate, $slot->getDate(), $this->templates->fill('remplacement', $parameters)))
                ->forRequest($request);
            try {
                $this->messenger->send($message, self::TEMPLATE, $parameters, null, [Reply::REPLACES]);
                ++$reached;
            } catch (SendRefused $e) {
                $message->failed($e->getMessage());
            }
            $this->em->persist($message);
            $this->em->flush();
        }
        if (0 === $reached) {
            $request->end(\App\Entity\ReplacementRequest::CANCELLED, $now);
            $this->em->flush();
        }

        return $reached;
    }

    /** Réponse à une demande : bouton « Je le remplace » ou « Pas cette fois ». */
    public function answer(\App\Entity\ReceivedMessage $received, \App\Entity\SentMessage $sent): void
    {
        if ($this->accepted($received->getText())) {
            $this->accept($sent, 'réponse WhatsApp', true);
        }
    }

    /**
     * La personne qui a reçu cette demande prend la place, si elle est encore libre.
     *
     * @param string $by               « réponse par e-mail »… pour l'alerte
     * @param bool   $writeReply   envoyer aussi la réponse par message ; sinon, l'appelant l'affiche
     *
     * @return string ce qui lui est répondu
     */
    public function accept(\App\Entity\SentMessage $sent, string $by, bool $writeReply = false): string
    {
        $reply = fn (string $text): string => $writeReply ? $this->write($sent->getPerson(), $text) : $text;
        $request = $sent->getRequest();
        $person = $sent->getPerson();
        if (null === $request) {
            return '';
        }
        $slot = $request->getAssignment();
        $date = Synchronizer::readableDate($slot->getDate()->format('Y-m-d'));
        $now = $this->clock->now();

        if (!$request->isOpen()) {
            return $reply(sprintf('Merci %s ! La place du %s est déjà prise.', self::firstName($person), $date));
        }
        // Le responsable a pu corriger le Sheet entre-temps.
        if ($slot->getPerson() !== $request->getAbsentee()) {
            $request->end(\App\Entity\ReplacementRequest::CANCELLED, $now);
            $this->em->flush();
            return $reply(sprintf('Merci %s ! Un responsable a déjà trouvé quelqu’un pour le %s.', self::firstName($person), $date));
        }
        if ([] !== $this->assignments->findBy(['date' => $slot->getDate(), 'person' => $person])) {
            return $reply(sprintf('Merci %s ! Tu es déjà au planning le %s, un responsable va voir.', self::firstName($person), $date));
        }

        try {
            $written = $this->synchronizer->replace($slot, $person, Status::Confirmed);
        } catch (\Throwable $e) {
            $this->logger->warning('Remplacement non écrit : {erreur}', ['erreur' => $e->getMessage()]);
            $written = false;
            $this->em->persist(new \App\Entity\Alert($slot->getQuarter(), sprintf('Le %s, %s : %s veut remplacer %s, mais le Google Sheet n’a pas pu être modifié (%s). Faites-le à la main.',
                $date, mb_strtolower($slot->getDuty()->getLabel()), self::firstName($person), $this->absenteeName($request), $e->getMessage()), $slot->getDuty()));
        }
        if (!$written) {
            $request->end(\App\Entity\ReplacementRequest::CANCELLED, $now);
            $this->em->flush();
            return $reply(sprintf('Merci %s ! Un responsable va revenir vers toi pour le %s.', self::firstName($person), $date));
        }

        $request->fill($person, $now);
        $this->em->persist(new \App\Entity\Alert($slot->getQuarter(), sprintf('Le %s, %s : %s remplace %s (%s).',
            $date, mb_strtolower($slot->getDuty()->getLabel()), self::firstName($person), $this->absenteeName($request), $by), $slot->getDuty()));
        $this->em->flush();

        $thanks = $reply(sprintf('Merci %s ! C’est noté : le %s, tu es au poste %s.', self::firstName($person), $date, self::duty($slot)));
        foreach ($this->sent->findBy(['request' => $request]) as $other) {
            if ($other->getPerson() !== $person && null !== $other->getExternalId()) {
                $this->write($other->getPerson(), sprintf('C’est réglé pour le %s, quelqu’un a pris la place. Merci %s !', $date, self::firstName($other->getPerson())));
            }
        }

        return $thanks;
    }

    /**
     * Demandes sans volontaire à l'échéance : le responsable est prévenu.
     *
     * @return int nombre de demandes closes
     */
    public function closeExpired(): int
    {
        $now = $this->clock->now();
        $closes = 0;
        foreach ($this->requests->overdue($now) as $request) {
            $slot = $request->getAssignment();
            $request->end(\App\Entity\ReplacementRequest::UNANSWERED, $now);
            $this->em->persist(new \App\Entity\Alert($slot->getQuarter(), sprintf('Le %s, %s : personne n’a accepté de remplacer %s. Trouvez un remplaçant et corrigez le Google Sheet.',
                Synchronizer::readableDate($slot->getDate()->format('Y-m-d')), mb_strtolower($slot->getDuty()->getLabel()), $this->absenteeName($request)), $slot->getDuty()));
            ++$closes;
        }
        $this->em->flush();

        return $closes;
    }

    /** La réponse accepte-t-elle ? « Pas cette fois » ou un autre texte : non. */
    private function accepted(string $text): bool
    {
        $text = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Text::key($text)));

        return \in_array($text, self::YES, true) && !\in_array($text, self::NO, true);
    }

    /** 48 heures au plus, et au plus tard la veille du samedi à 20 h. */
    private function deadline(\App\Entity\Assignment $slot, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $eve = new \DateTimeImmutable($slot->getDate()->format('Y-m-d').' 20:00', new \DateTimeZone('Europe/Paris'));
        $dueDate = min($now->modify(self::DELAY), $eve->modify('-1 day'));

        // Désistement de dernière minute : quelques heures quand même.
        return $dueDate > $now ? $dueDate : $now->modify('+3 hours');
    }

    /** Par WhatsApp, possible seulement dans les 24 h qui suivent un message de la personne. Un refus est ignoré. */
    private function write(\App\Entity\Person $person, string $text): string
    {
        $this->messenger->write($person, $text);

        return $text;
    }

    private function absenteeName(\App\Entity\ReplacementRequest $request): string
    {
        return null === $request->getAbsentee() ? $request->getAssignment()->getNameInSheet() : self::firstName($request->getAbsentee());
    }

    private static function firstName(\App\Entity\Person $person): string
    {
        return $person->getFirstName();
    }

    /** « sonorisation » : les postes sont libres, on évite l'article. */
    private static function duty(\App\Entity\Assignment $slot): string
    {
        return mb_strtolower($slot->getDuty()->getLabel());
    }
}
