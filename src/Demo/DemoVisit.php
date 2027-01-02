<?php

namespace App\Demo;

use App\Entity\Assignment;
use App\Entity\Duty;
use App\Entity\Event;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Entity\Role;
use App\Entity\Venue;
use App\Planning\Quarter\QuarterPeriod;
use App\Planning\Status;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The invented volunteer of the demo (Camille) and her services, built in memory for each page and each message:
 * nothing is read from or written to the database. The quarter is the next one, so that the dates stay to come.
 */
final class DemoVisit
{
    public const FIRST_NAME = 'Camille';
    public const COLLEAGUE = 'Noah';

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    public function period(): QuarterPeriod
    {
        return QuarterPeriod::nextAfter($this->clock->now());
    }

    public function person(string $language): Person
    {
        $person = new Person(self::FIRST_NAME.' Martin');
        $person->identify(self::FIRST_NAME, 'Martin');
        $person->setEmail('camille@example.org');
        $person->setPhone('+33600000001');
        $person->chooseChannel(Person::CHANNEL_WHATSAPP);
        $person->giveWhatsappConsent(true);
        $person->setLanguage($language);

        return $person;
    }

    /**
     * Her three services of the quarter: [Saturday (Y-m-d), duty], by number (the id shown in the forms).
     *
     * @return array<int, array{string, string}>
     */
    public function services(string $language): array
    {
        $saturdays = $this->period()->saturdays();
        $sound = $this->translator->trans('sound', [], null, $language);
        $slides = $this->translator->trans('slides', [], null, $language);

        return [1 => [$saturdays[1], $sound], 2 => [$saturdays[5], $slides], 3 => [$saturdays[10], $sound]];
    }

    /**
     * The Saturday and the duty of the replacement she is asked for.
     *
     * @return array{string, string}
     */
    public function replacement(string $language): array
    {
        return [$this->period()->saturdays()[3], $this->translator->trans('sound', [], null, $language)];
    }

    /**
     * The services as slots, as the "My services" page shows them.
     *
     * @param list<int> $withdrawn the numbers of the services she said she cannot do
     *
     * @return list<Assignment>
     */
    public function slots(Person $person, string $language, array $withdrawn = []): array
    {
        $venue = new Venue($this->translator->trans('Main hall', [], null, $language));
        $event = new Event($this->translator->trans('Saturday morning', [], null, $language), $venue, 0, '10:00');
        $quarter = new Quarter($this->period()->labelIn($language), 'demo');
        $slots = [];
        foreach ($this->services($language) as $number => [$date, $duty]) {
            $slot = new Assignment($quarter, new \DateTimeImmutable($date), new Duty($event, 'demo'.$number, new Role(ucfirst($duty)), $duty), 0);
            $slot->assign($person, $person->getName(), 'demo', \in_array($number, $withdrawn, true) ? Status::Refused : (1 === $number ? Status::Confirmed : Status::Planned));
            (new \ReflectionProperty(Assignment::class, 'id'))->setValue($slot, $number);
            $slots[] = $slot;
        }

        return $slots;
    }
}
