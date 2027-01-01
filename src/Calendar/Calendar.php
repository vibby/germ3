<?php

namespace App\Calendar;

use App\Language\InLanguage;
use App\Entity\Assignment;
use App\Entity\Person;
use App\Planning\Status;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A person's personal calendar: an iCal feed of their services, which
 * Google Calendar, the iPhone or Outlook subscribe to.
 *
 * The link does not expire: a calendar polls it for months. Its token is not
 * stored: it is a signature (HMAC) of the person's id and of a version,
 * computed with the application secret. Renewing the link changes the version.
 */
final class Calendar
{
    /** Past services stay visible for two months. */
    private const SINCE = '-2 months';
    private const OPEN_DURATION = 'PT2H';
    private const TIMEZONE = 'Europe/Paris';

    public function __construct(
        #[Autowire('%kernel.secret%')] private readonly string $secret,
        private readonly EntityManagerInterface $em,
        private readonly UrlGeneratorInterface $urls,
        private readonly ClockInterface $clock,
        private readonly \App\Messaging\Outgoing $outgoing,
    ) {
    }

    public function token(\App\Entity\Person $person): string
    {
        $signature = hash_hmac('sha256', sprintf('agenda:%d:%d', $person->getId(), $person->getCalendarVersion()), $this->secret, true);

        return rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    /** The feed's https address. */
    public function url(\App\Entity\Person $person): string
    {
        return $this->urls->generate('calendar_feed', ['_locale' => InLanguage::of($person), 'id' => $person->getId(), 'token' => $this->token($person)], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /** For the iPhone, the Mac and Outlook: the link opens the subscription. */
    public function webcalUrl(\App\Entity\Person $person): string
    {
        return (string) preg_replace('#^https?://#', 'webcal://', $this->url($person));
    }

    public function googleUrl(\App\Entity\Person $person): string
    {
        return 'https://calendar.google.com/calendar/render?cid='.rawurlencode($this->webcalUrl($person));
    }

    /** @return array{https: string, webcal: string, google: string} */
    public function links(\App\Entity\Person $person): array
    {
        return ['https' => $this->url($person), 'webcal' => $this->webcalUrl($person), 'google' => $this->googleUrl($person)];
    }

    public function find(int $id, string $token): ?\App\Entity\Person
    {
        $person = $this->em->find(\App\Entity\Person::class, $id);

        return null !== $person && hash_equals($this->token($person), $token) ? $person : null;
    }

    /** The iCal feed (RFC 5545) of the person's services. */
    public function ics(\App\Entity\Person $person): string
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $rows = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//germ//Planning des services//FR',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.self::text($this->outgoing->to($person, 'My services (germ)')),
            'X-WR-TIMEZONE:'.self::TIMEZONE,
            'REFRESH-INTERVAL;VALUE=DURATION:PT6H',
            'X-PUBLISHED-TTL:PT6H',
            ...self::timezone(),
        ];
        $host = (string) parse_url($this->urls->generate('home', [], UrlGeneratorInterface::ABSOLUTE_URL), \PHP_URL_HOST);
        foreach ($this->services($person) as $service) {
            $event = $service->getDuty()->getEvent();
            $date = $service->getDate();
            $time = $event->getTime();
            $evt = [
                'BEGIN:VEVENT',
                sprintf('UID:service-%d@%s', $service->getId(), $host),
                'DTSTAMP:'.$now->format('Ymd\THis\Z'),
                'LAST-MODIFIED:'.$service->getModifiedAt()->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'),
            ];
            if (null !== $time && 1 === preg_match('/^(\d{1,2}):(\d{2})$/', $time, $hm)) {
                $start = new \DateTimeImmutable($date->format('Y-m-d').' '.sprintf('%02d:%02d', $hm[1], $hm[2]), new \DateTimeZone(self::TIMEZONE));
                $evt[] = 'DTSTART;TZID='.self::TIMEZONE.':'.$start->format('Ymd\THis');
                $evt[] = 'DTEND;TZID='.self::TIMEZONE.':'.$start->add(new \DateInterval(self::OPEN_DURATION))->format('Ymd\THis');
            } else {
                $evt[] = 'DTSTART;VALUE=DATE:'.$date->format('Ymd');
                $evt[] = 'DTEND;VALUE=DATE:'.$date->modify('+1 day')->format('Ymd');
                $evt[] = 'TRANSP:TRANSPARENT';
            }
            $confirmed = Status::Confirmed === $service->getStatus();
            $evt[] = 'SUMMARY:'.self::text(sprintf('%s · %s', $service->getDuty()->getLabel(), $event->getLabel()));
            $evt[] = 'LOCATION:'.self::text($event->getVenue()->getName());
            $evt[] = 'DESCRIPTION:'.self::text($this->outgoing->to($person, $confirmed ? "%duty%: confirmed.\nCan’t come? Tell the schedule assistant, or use your services page." : "%duty%: not confirmed yet.\nCan’t come? Tell the schedule assistant, or use your services page.", ['%duty%' => $service->getDuty()->getLabel()]));
            $evt[] = 'STATUS:'.($confirmed ? 'CONFIRMED' : 'TENTATIVE');
            $evt[] = 'END:VEVENT';
            array_push($rows, ...$evt);
        }
        $rows[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $rows))."\r\n";
    }

    /** @return list<\App\Entity\Assignment> except those the person withdrew from */
    private function services(\App\Entity\Person $person): array
    {
        $since = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE))->modify(self::SINCE)->format('Y-m-d'));

        return $this->em->createQueryBuilder()
            ->select('a', 'p', 'e', 'l')
            ->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')
            ->join('p.event', 'e')
            ->join('e.venue', 'l')
            ->where('a.person = :person')
            ->andWhere('a.date >= :since')
            ->andWhere('a.status != :refused')
            ->setParameter('person', $person)
            ->setParameter('since', $since, Types::DATE_IMMUTABLE)
            ->setParameter('refused', Status::Refused)
            ->orderBy('a.date', 'ASC')
            ->addOrderBy('a.position', 'ASC')
            ->getQuery()->getResult();
    }

    private static function text(string $text): string
    {
        return strtr($text, ['\\' => '\\\\', ';' => '\;', ',' => '\,', "\r\n" => '\n', "\n" => '\n']);
    }

    /** Lines of 75 bytes at most, without splitting a character. */
    private static function fold(string $row): string
    {
        $parts = [];
        while (\strlen($row) > 75) {
            $cut = 75 - ([] === $parts ? 0 : 1);
            while ($cut > 0 && 0x80 === (\ord($row[$cut]) & 0xC0)) {
                --$cut;
            }
            $parts[] = substr($row, 0, $cut);
            $row = substr($row, $cut);
        }
        $parts[] = $row;

        return implode("\r\n ", $parts);
    }

    /** @return list<string> the Paris time zone, summer time included */
    private static function timezone(): array
    {
        return [
            'BEGIN:VTIMEZONE',
            'TZID:'.self::TIMEZONE,
            'BEGIN:DAYLIGHT',
            'TZOFFSETFROM:+0100',
            'TZOFFSETTO:+0200',
            'TZNAME:CEST',
            'DTSTART:19700329T020000',
            'RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU',
            'END:DAYLIGHT',
            'BEGIN:STANDARD',
            'TZOFFSETFROM:+0200',
            'TZOFFSETTO:+0100',
            'TZNAME:CET',
            'DTSTART:19701025T030000',
            'RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU',
            'END:STANDARD',
            'END:VTIMEZONE',
        ];
    }
}
