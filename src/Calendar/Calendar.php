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
 * L'agenda personnel d'une personne au planning : un flux iCal de ses
 * services, auquel Google Agenda, l'iPhone ou Outlook s'abonnent.
 *
 * Le lien ne périme pas : un agenda l'interroge pendant des mois. Son jeton
 * n'est pas gardé : c'est une signature (HMAC) de l'identifiant de la personne
 * et d'une version, calculée avec le secret de l'application. Renouveler le
 * lien change la version.
 */
final class Calendar
{
    /** Les services passés restent visibles deux mois. */
    private const SINCE = '-2 months';
    private const OPEN_DURATION = 'PT2H';
    private const TIMEZONE = 'Europe/Paris';

    public function __construct(
        #[Autowire('%kernel.secret%')] private readonly string $secret,
        private readonly EntityManagerInterface $em,
        private readonly UrlGeneratorInterface $urls,
        private readonly ClockInterface $clock,
    ) {
    }

    public function token(\App\Entity\Person $personne): string
    {
        $signature = hash_hmac('sha256', sprintf('agenda:%d:%d', $personne->getId(), $personne->getCalendarVersion()), $this->secret, true);

        return rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    /** L'adresse https du flux. */
    public function url(\App\Entity\Person $personne): string
    {
        return $this->urls->generate('calendar_feed', ['_locale' => InLanguage::of($personne), 'id' => $personne->getId(), 'jeton' => $this->token($personne)], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /** Pour l'iPhone, le Mac et Outlook : le lien ouvre l'abonnement. */
    public function webcalUrl(\App\Entity\Person $personne): string
    {
        return (string) preg_replace('#^https?://#', 'webcal://', $this->url($personne));
    }

    public function googleUrl(\App\Entity\Person $personne): string
    {
        return 'https://calendar.google.com/calendar/render?cid='.rawurlencode($this->webcalUrl($personne));
    }

    /** @return array{https: string, webcal: string, google: string} */
    public function links(\App\Entity\Person $personne): array
    {
        return ['https' => $this->url($personne), 'webcal' => $this->webcalUrl($personne), 'google' => $this->googleUrl($personne)];
    }

    public function find(int $id, string $jeton): ?\App\Entity\Person
    {
        $personne = $this->em->find(\App\Entity\Person::class, $id);

        return null !== $personne && hash_equals($this->token($personne), $jeton) ? $personne : null;
    }

    /** Le flux iCal (RFC 5545) des services de la personne. */
    public function ics(\App\Entity\Person $personne): string
    {
        $maintenant = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $lignes = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//germ//Planning des services//FR',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:Mes services (germ)',
            'X-WR-TIMEZONE:'.self::TIMEZONE,
            'REFRESH-INTERVAL;VALUE=DURATION:PT6H',
            'X-PUBLISHED-TTL:PT6H',
            ...self::timezone(),
        ];
        $hote = (string) parse_url($this->urls->generate('home', [], UrlGeneratorInterface::ABSOLUTE_URL), \PHP_URL_HOST);
        foreach ($this->services($personne) as $service) {
            $evenement = $service->getDuty()->getEvent();
            $date = $service->getDate();
            $heure = $evenement->getTime();
            $evt = [
                'BEGIN:VEVENT',
                sprintf('UID:service-%d@%s', $service->getId(), $hote),
                'DTSTAMP:'.$maintenant->format('Ymd\THis\Z'),
                'LAST-MODIFIED:'.$service->getModifiedAt()->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'),
            ];
            if (null !== $heure && 1 === preg_match('/^(\d{1,2}):(\d{2})$/', $heure, $hm)) {
                $debut = new \DateTimeImmutable($date->format('Y-m-d').' '.sprintf('%02d:%02d', $hm[1], $hm[2]), new \DateTimeZone(self::TIMEZONE));
                $evt[] = 'DTSTART;TZID='.self::TIMEZONE.':'.$debut->format('Ymd\THis');
                $evt[] = 'DTEND;TZID='.self::TIMEZONE.':'.$debut->add(new \DateInterval(self::OPEN_DURATION))->format('Ymd\THis');
            } else {
                $evt[] = 'DTSTART;VALUE=DATE:'.$date->format('Ymd');
                $evt[] = 'DTEND;VALUE=DATE:'.$date->modify('+1 day')->format('Ymd');
                $evt[] = 'TRANSP:TRANSPARENT';
            }
            $confirme = Status::Confirmed === $service->getStatus();
            $evt[] = 'SUMMARY:'.self::text(sprintf('%s · %s', $service->getDuty()->getLabel(), $evenement->getLabel()));
            $evt[] = 'LOCATION:'.self::text($evenement->getVenue()->getName());
            $evt[] = 'DESCRIPTION:'.self::text(sprintf("%s : %s.\nTu ne peux pas venir ? Dis-le à l’assistant du planning, ou sur ta page de services.", $service->getDuty()->getLabel(), $confirme ? 'confirmé' : 'pas encore confirmé'));
            $evt[] = 'STATUS:'.($confirme ? 'CONFIRMED' : 'TENTATIVE');
            $evt[] = 'END:VEVENT';
            array_push($lignes, ...$evt);
        }
        $lignes[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $lignes))."\r\n";
    }

    /** @return list<\App\Entity\Assignment> sauf ceux dont la personne s'est désistée */
    private function services(\App\Entity\Person $personne): array
    {
        $depuis = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE))->modify(self::SINCE)->format('Y-m-d'));

        return $this->em->createQueryBuilder()
            ->select('a', 'p', 'e', 'l')
            ->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')
            ->join('p.event', 'e')
            ->join('e.venue', 'l')
            ->where('a.person = :personne')
            ->andWhere('a.date >= :depuis')
            ->andWhere('a.status != :refuse')
            ->setParameter('personne', $personne)
            ->setParameter('depuis', $depuis, Types::DATE_IMMUTABLE)
            ->setParameter('refuse', Status::Refused)
            ->orderBy('a.date', 'ASC')
            ->addOrderBy('a.position', 'ASC')
            ->getQuery()->getResult();
    }

    private static function text(string $texte): string
    {
        return strtr($texte, ['\\' => '\\\\', ';' => '\;', ',' => '\,', "\r\n" => '\n', "\n" => '\n']);
    }

    /** Lignes de 75 octets au plus, sans couper un caractère. */
    private static function fold(string $ligne): string
    {
        $morceaux = [];
        while (\strlen($ligne) > 75) {
            $coupe = 75 - ([] === $morceaux ? 0 : 1);
            while ($coupe > 0 && 0x80 === (\ord($ligne[$coupe]) & 0xC0)) {
                --$coupe;
            }
            $morceaux[] = substr($ligne, 0, $coupe);
            $ligne = substr($ligne, $coupe);
        }
        $morceaux[] = $ligne;

        return implode("\r\n ", $morceaux);
    }

    /** @return list<string> le fuseau de Paris, heure d'été comprise */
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
