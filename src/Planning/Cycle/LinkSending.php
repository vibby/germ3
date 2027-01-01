<?php

namespace App\Planning\Cycle;

use App\Messaging\MessageLanguage;

use App\Entity\Alert;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Messaging\Messenger;
use App\Messaging\Templates\Templates;
use App\Planning\Availability\Availabilities;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Repository\SentMessageRepository;
use App\Repository\PersonRepository;
use App\Whatsapp\SendRefused;
use Doctrine\ORM\EntityManagerInterface;

/**
 * D-30: sends each volunteer (a person who holds at least one position) their
 * personal link to their availability by WhatsApp. Run again, the step does
 * not write twice to the same person.
 */
final class LinkSending implements CycleStep
{
    /** Template to have approved by Meta (Settings › WhatsApp). */
    public const TEMPLATE = 'lien_disponibilites';
    public const TEXT = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. Le planning de {{2}} se prépare : indique les samedis où tu es disponible. Sans réponse, tu es compté disponible tout le trimestre.';
    public const EXAMPLE = ['Camille', 'janvier – mars 2027'];
    public const BUTTON = 'Mes disponibilités';

    public function __construct(
        private readonly \App\Repository\PersonRepository $people,
        private readonly \App\Repository\SentMessageRepository $sent,
        private readonly Availabilities $availabilities,
        private readonly Messenger $messenger,
        private readonly EntityManagerInterface $em,
        private readonly \App\Planning\Alerts $alerts,
        private readonly QuarterGenerator $generator,
        private readonly Templates $templates,
    ) {
    }

    public function code(): string
    {
        return 'disponibilites';
    }

    public function run(QuarterPeriod $period): Summary
    {
        $start = $period->start();
        $already = 0;
        $byChannel = [];
        $unreachable = $unreachableAlert = $failures = [];
        foreach ($this->people->findBy([], ['name' => 'ASC']) as $person) {
            if ([] === $person->getRoles()) {
                continue;
            }
            if (null !== $absence = $this->messenger->obstacle($person)) {
                $unreachable[] = self::firstName($person);
                $unreachableAlert[] = \App\Planning\Alerts::trans('%name% (%reason%)', ['%name%' => self::firstName($person), '%reason%' => \App\Planning\Alerts::trans($absence)]);
                continue;
            }
            if ($this->alreadySent($person, $start)) {
                ++$already;
                continue;
            }
            $firstName = self::firstName($person);
            $parameters = static fn (string $language): array => [$firstName, MessageLanguage::quarter($period, $language)];
            $message = (new \App\Entity\SentMessage($person, $start, $this->templates->fill('disponibilites', $parameters('fr'))))
                ->forSubject(\App\Entity\SentMessage::SUBJECT_AVAILABILITY);
            $token = $this->availabilities->createLink($person, $period);
            try {
                $this->messenger->send($message, 'disponibilites', $parameters, $token, []);
                $byChannel[$person->getChannel()] = ($byChannel[$person->getChannel()] ?? 0) + 1;
            } catch (SendRefused $e) {
                $message->failed($e->getMessage());
                // The link went nowhere: it must not linger.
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
            throw \App\Language\Failure::translatable('No link sent (%error%).', ['%error%' => (string) reset($failures)]);
        }

        $summary = 0 === $reached ? (new Summary())->with('No link sent.') : (new Summary())->with('%count% link(s) sent: %channels%.', ['%count%' => (string) $reached, '%channels%' => Summary::byChannel($byChannel)]);
        if ($already > 0) {
            $summary = $summary->with('%count% already sent before.', ['%count%' => (string) $already]);
        }
        $toNotifyAlert = [];
        if ([] !== $unreachable) {
            $toNotifyAlert[] = \App\Planning\Alerts::trans('cannot be reached: %names%', ['%names%' => \App\Planning\Alerts::list($unreachableAlert, ',')]);
        }
        if ([] !== $failures) {
            $toNotifyAlert[] = \App\Planning\Alerts::trans('sending refused: %names%', ['%names%' => implode(', ', array_keys($failures))]);
        }
        if ([] !== $toNotifyAlert) {
            $summary = $summary->with('To be told another way (%people%).', ['%people%' => \App\Planning\Alerts::list($toNotifyAlert, ';')]);
            $this->alerts->add($this->generator->quarterOf($period), 'Availability for %quarter%: %people%. Create them a link from the availability page, or invite them from their record to choose how to receive the messages.', ['%quarter%' => \App\Planning\Alerts::quarter($period), '%people%' => \App\Planning\Alerts::list($toNotifyAlert, ';')]);
            $this->em->flush();
        }

        return $summary;
    }

    private function alreadySent(\App\Entity\Person $person, \DateTimeImmutable $start): bool
    {
        foreach ($this->sent->findBy(['person' => $person, 'subject' => \App\Entity\SentMessage::SUBJECT_AVAILABILITY, 'date' => $start]) as $message) {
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
