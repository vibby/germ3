<?php

namespace App\Planning\Cycle;

use App\Entity\Alert;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Messaging\Messenger;
use App\Messaging\Templates\Templates;
use App\Messaging\Reply;
use App\Planning\Availability\Availabilities;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Repository\AssignmentRepository;
use App\Repository\SentMessageRepository;
use App\Whatsapp\SendRefused;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * J-15, après le remplissage : chaque personne placée reçoit la liste de ses
 * services du trimestre, avec « Tout est bon » et un lien vers ses
 * disponibilités. Une personne placée nulle part ne reçoit rien. Relancée,
 * l'étape n'écrit pas deux fois à la même personne.
 */
final class SabbathMessages implements CycleStep
{
    /** Modèle à faire approuver par Meta (Paramètres › WhatsApp). */
    public const TEMPLATE = 'services_du_trimestre';
    public const TEXT = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. Voici tes services de {{2}} : {{3}}. Si tout est bon, dis-le-nous ; sinon, modifie tes disponibilités et ta place sera proposée à quelqu’un d’autre.';
    public const EXAMPLE = ['Camille', 'janvier – mars 2027', 'samedi 2 janv. (sonorisation), samedi 6 mars (vidéo)'];
    public const BUTTON_YES = 'Tout est bon';

    public function __construct(
        private readonly QuarterGenerator $generator,
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly \App\Repository\SentMessageRepository $sent,
        private readonly Availabilities $availabilities,
        private readonly Messenger $messenger,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly Templates $templates,
    ) {
    }

    public function code(): string
    {
        return 'sabbats';
    }

    public function run(QuarterPeriod $period): string
    {
        $quarter = $this->generator->quarterOf($period)
            ?? throw new \RuntimeException('aucun Google Sheet n’est relié à ce trimestre.');
        $start = $period->start();
        $already = 0;
        $byChannel = [];
        $unreachable = $failures = [];
        foreach ($this->services($quarter) as $id => ['personne' => $person, 'services' => $services]) {
            if (null !== $absence = $this->messenger->obstacle($person)) {
                $unreachable[] = sprintf('%s (%s)', self::firstName($person), $absence);
                continue;
            }
            if ($this->alreadySent($person, $start)) {
                ++$already;
                continue;
            }
            $parameters = [self::firstName($person), mb_strtolower($period->label()), implode(', ', $services)];
            $message = (new \App\Entity\SentMessage($person, $start, $this->templates->fill('services', $parameters), $this->clock->now()))
                ->forSubject(\App\Entity\SentMessage::SUBJECT_SERVICES);
            $token = $this->availabilities->createLink($person, $period);
            try {
                $this->messenger->send($message, self::TEMPLATE, $parameters, $token, [Reply::ALL_GOOD]);
                $byChannel[$person->getChannel()] = ($byChannel[$person->getChannel()] ?? 0) + 1;
            } catch (SendRefused $e) {
                $message->failed($e->getMessage());
                $this->availabilities->revoke($person, $period);
                $failures[self::firstName($person)] = $e->getMessage();
            }
            $this->em->persist($message);
            $this->em->flush();
        }

        // Personne de joignable faute de WhatsApp : l'étape sera relancée une fois WhatsApp prêt.
        $reached = array_sum($byChannel);
        if (0 === $reached + $already && [] !== $unreachable && !$this->messenger->whatsappIsReady()) {
            throw new \RuntimeException('WhatsApp is not configured.');
        }
        // Tout a échoué : sans doute le modèle n'est pas approuvé. L'étape sera relancée.
        if (0 === $reached && [] !== $failures) {
            throw new \RuntimeException(sprintf('aucun message envoyé (%s).', reset($failures)));
        }

        $summary = 0 === $reached ? 'Personne n’a reçu ses services.' : sprintf('%d personne(s) ont reçu leurs services'.' : %s.', $reached, Messenger::split($byChannel));
        if ($already > 0) {
            $summary .= sprintf(' %d déjà prévenue(s) avant.', $already);
        }
        $toNotify = [];
        if ([] !== $unreachable) {
            $toNotify[] = 'impossible à joindre : '.implode(', ', $unreachable);
        }
        if ([] !== $failures) {
            $toNotify[] = 'envoi refusé : '.implode(', ', array_keys($failures));
        }
        if ([] !== $toNotify) {
            $summary .= ' À prévenir autrement ('.implode(' ; ', $toNotify).').';
            $this->em->persist(new \App\Entity\Alert($quarter, sprintf('Services de %s : %s. Depuis leur fiche, invitez-les à choisir comment recevoir les messages.', mb_strtolower($period->label()), implode(' ; ', $toNotify))));
            $this->em->flush();
        }

        return $summary;
    }

    /**
     * Les services à venir de chacun, par date : « samedi 2 janv. (sonorisation) ».
     *
     * @return array<int, array{personne: \App\Entity\Person, services: list<string>}>
     */
    private function services(\App\Entity\Quarter $quarter): array
    {
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d');
        $byPerson = $duties = [];
        foreach ($this->assignments->findBy(['quarter' => $quarter], ['date' => 'ASC']) as $slot) {
            $person = $slot->getPerson();
            $date = $slot->getDate()->format('Y-m-d');
            if (null === $person || $date < $today || Status::Refused === $slot->getStatus()) {
                continue;
            }
            $byPerson[$person->getId()] = $person;
            $duties[$person->getId()][$date][$slot->getDuty()->getRank().'-'.$slot->getDuty()->getId()] = mb_strtolower($slot->getDuty()->getLabel());
        }
        uasort($byPerson, fn (\App\Entity\Person $a, \App\Entity\Person $b) => $a->getName() <=> $b->getName());

        $services = [];
        foreach ($byPerson as $id => $person) {
            $rows = [];
            ksort($duties[$id]);
            foreach ($duties[$id] as $date => $labels) {
                ksort($labels, \SORT_NATURAL);
                $rows[] = sprintf('%s (%s)', Synchronizer::readableDate($date), implode(' et ', array_unique($labels)));
            }
            $services[$id] = ['personne' => $person, 'services' => $rows];
        }

        return $services;
    }

    private function alreadySent(\App\Entity\Person $person, \DateTimeImmutable $start): bool
    {
        foreach ($this->sent->findBy(['person' => $person, 'subject' => \App\Entity\SentMessage::SUBJECT_SERVICES, 'date' => $start]) as $message) {
            if (null !== $message->getExternalId()) {
                return true;
            }
        }

        return false;
    }

    private static function firstName(\App\Entity\Person $person): string
    {
        return $person->getFirstName();
    }
}
