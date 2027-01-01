<?php

namespace App\Planning\Cycle;

use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\SentMessage;
use App\Messaging\MessageLanguage;
use App\Messaging\Messenger;
use App\Messaging\Templates\Templates;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Planning\Status;
use App\Whatsapp\SendRefused;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Three days before the end of a quarter, each person who served in it receives a word of thanks
 * with the number of their services. Whoever did not serve receives nothing. Run again, the step
 * does not write twice to the same person. The step belongs to the next quarter's cycle: it thanks
 * for the one ending.
 */
final class Thanks implements CycleStep
{
    /** Template to have approved by Meta (Settings › WhatsApp). */
    public const TEMPLATE = 'merci_trimestre';
    public const TEXT = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. En {{2}}, tu as assuré {{3}} au planning. Merci beaucoup pour ton aide et ton engagement !';
    public const EXAMPLE = ['Camille', 'janvier – mars 2027', '6 services'];

    public function __construct(
        private readonly QuarterGenerator $generator,
        private readonly EntityManagerInterface $em,
        private readonly Messenger $messenger,
        private readonly Templates $templates,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    public function code(): string
    {
        return 'merci';
    }

    public function run(QuarterPeriod $period): Summary
    {
        $ending = $period->previous();
        $quarter = $this->generator->quarterOf($ending);
        if (null === $quarter) {
            return (new Summary())->with('Nobody to thank: the quarter ending is not in germ.');
        }
        $count = [];
        $people = [];
        foreach ($this->em->getRepository(Assignment::class)->findBy(['quarter' => $quarter]) as $a) {
            $person = $a->getPerson();
            if (null === $person || $a->isNote() || Status::Refused === $a->getStatus()) {
                continue;
            }
            $people[$person->getId()] = $person;
            $count[$person->getId()] = ($count[$person->getId()] ?? 0) + 1;
        }
        uasort($people, static fn (Person $a, Person $b) => $a->getName() <=> $b->getName());
        $day = $period->start();
        $byChannel = [];
        $already = 0;
        $unreachable = $failures = [];
        foreach ($people as $id => $person) {
            if (null !== $this->messenger->obstacle($person)) {
                $unreachable[] = $person->getFirstName();
                continue;
            }
            if ($this->alreadySent($person, $day)) {
                ++$already;
                continue;
            }
            $n = $count[$id];
            $firstName = $person->getFirstName();
            $parameters = fn (string $language): array => [
                $firstName, MessageLanguage::quarter($ending, $language),
                $this->translator->trans('{1}1 service|]1,Inf[%count% services', ['%count%' => $n], null, $language),
            ];
            $message = (new SentMessage($person, $day, $this->templates->fill('merci', $parameters('fr')), $this->clock->now()))
                ->forSubject(SentMessage::SUBJECT_THANKS);
            try {
                $this->messenger->send($message, 'merci', $parameters);
                $byChannel[$person->getChannel()] = ($byChannel[$person->getChannel()] ?? 0) + 1;
            } catch (SendRefused $e) {
                $message->failed($e->getMessage());
                $failures[$firstName] = $e->getMessage();
            }
            $this->em->persist($message);
            $this->em->flush();
        }
        $reached = array_sum($byChannel);
        // Everything failed: the template is probably not approved yet. The step will run again.
        if (0 === $reached && [] !== $failures) {
            throw \App\Language\Failure::translatable('No message sent (%error%).', ['%error%' => (string) reset($failures)]);
        }
        $summary = 0 === $reached
            ? (new Summary())->with('Nobody was thanked.')
            : (new Summary())->with('%count% person(s) thanked for the quarter: %channels%.', ['%count%' => (string) $reached, '%channels%' => Summary::byChannel($byChannel)]);
        if ($already > 0) {
            $summary = $summary->with('%count% already told before.', ['%count%' => (string) $already]);
        }
        if ([] !== $unreachable) {
            $summary = $summary->with('Not reached: %names%.', ['%names%' => implode(', ', $unreachable)]);
        }

        return $summary;
    }

    private function alreadySent(Person $person, \DateTimeImmutable $day): bool
    {
        foreach ($this->em->getRepository(SentMessage::class)->findBy(['person' => $person, 'subject' => SentMessage::SUBJECT_THANKS, 'date' => $day]) as $message) {
            if (null !== $message->getExternalId()) {
                return true;
            }
        }

        return false;
    }
}
