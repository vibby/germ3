<?php

namespace App\Planning\Cycle;

use App\Messaging\MessageLanguage;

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
 * D-15, after the filling: each placed person receives the list of their
 * services for the quarter, with "Tout est bon" and a link to their
 * availability. A person placed nowhere receives nothing. Run again, the step
 * does not write twice to the same person.
 */
final class SabbathMessages implements CycleStep
{
    /** Template to have approved by Meta (Settings › WhatsApp). */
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
        private readonly \App\Planning\Alerts $alerts,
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
        $unreachable = $unreachableAlert = $failures = [];
        foreach ($this->services($quarter) as $id => ['person' => $person, 'services' => $services]) {
            if (null !== $absence = $this->messenger->obstacle($person)) {
                $unreachable[] = sprintf('%s (%s)', self::firstName($person), \App\Language\Translatable::french($absence));
                $unreachableAlert[] = \App\Planning\Alerts::trans('%name% (%reason%)', ['%name%' => self::firstName($person), '%reason%' => \App\Planning\Alerts::trans($absence)]);
                continue;
            }
            if ($this->alreadySent($person, $start)) {
                ++$already;
                continue;
            }
            $firstName = self::firstName($person);
            $parameters = static fn (string $language): array => [$firstName, MessageLanguage::quarter($period, $language), implode(', ', $services($language))];
            $message = (new \App\Entity\SentMessage($person, $start, $this->templates->fill('services', $parameters('fr')), $this->clock->now()))
                ->forSubject(\App\Entity\SentMessage::SUBJECT_SERVICES);
            $token = $this->availabilities->createLink($person, $period);
            try {
                $this->messenger->send($message, 'services', $parameters, $token, [Reply::ALL_GOOD]);
                $byChannel[$person->getChannel()] = ($byChannel[$person->getChannel()] ?? 0) + 1;
            } catch (SendRefused $e) {
                $message->failed($e->getMessage());
                $this->availabilities->revoke($person, $period);
                $failures[self::firstName($person)] = $e->getMessage();
            }
            $this->em->persist($message);
            $this->em->flush();
        }

        // Nobody reachable for lack of WhatsApp: the step will run again once WhatsApp is ready.
        $reached = array_sum($byChannel);
        if (0 === $reached + $already && [] !== $unreachable && !$this->messenger->whatsappIsReady()) {
            throw new \RuntimeException('WhatsApp is not configured.');
        }
        // Everything failed: the template is probably not approved. The step will run again.
        if (0 === $reached && [] !== $failures) {
            throw new \RuntimeException(sprintf('aucun message envoyé (%s).', reset($failures)));
        }

        $summary = 0 === $reached ? 'Personne n’a reçu ses services.' : sprintf('%d personne(s) ont reçu leurs services'.' : %s.', $reached, Messenger::split($byChannel));
        if ($already > 0) {
            $summary .= sprintf(' %d déjà prévenue(s) avant.', $already);
        }
        $toNotify = $toNotifyAlert = [];
        if ([] !== $unreachable) {
            $toNotify[] = 'impossible à joindre : '.implode(', ', $unreachable);
            $toNotifyAlert[] = \App\Planning\Alerts::trans('cannot be reached: %names%', ['%names%' => \App\Planning\Alerts::list($unreachableAlert, ',')]);
        }
        if ([] !== $failures) {
            $toNotify[] = 'envoi refusé : '.implode(', ', array_keys($failures));
            $toNotifyAlert[] = \App\Planning\Alerts::trans('sending refused: %names%', ['%names%' => implode(', ', array_keys($failures))]);
        }
        if ([] !== $toNotify) {
            $summary .= ' À prévenir autrement ('.implode(' ; ', $toNotify).').';
            $this->alerts->add($quarter, 'Services of %quarter%: %people%. From their record, invite them to choose how to receive the messages.', ['%quarter%' => \App\Planning\Alerts::quarter($period), '%people%' => \App\Planning\Alerts::list($toNotifyAlert, ';')]);
            $this->em->flush();
        }

        return $summary;
    }

    /**
     * Everyone's upcoming services, by date: "samedi 2 janv. (sonorisation)".
     *
     * @return array<int, array{person: \App\Entity\Person, services: callable(string): list<string>}>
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
            $days = $duties[$id];
            ksort($days);
            // « samedi 2 janv. (sonorisation et vidéo) », in a language.
            $rows = static function (string $language) use ($days): array {
                $rows = [];
                foreach ($days as $date => $labels) {
                    ksort($labels, \SORT_NATURAL);
                    $rows[] = sprintf('%s (%s)', MessageLanguage::day((string) $date, $language), MessageLanguage::list(array_unique($labels), $language));
                }

                return $rows;
            };
            $services[$id] = ['person' => $person, 'services' => $rows];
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
