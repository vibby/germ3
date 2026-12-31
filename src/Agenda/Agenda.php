<?php

namespace App\Agenda;

use App\Entity\Assignment;
use App\Entity\Person;
use App\Planning\Statut;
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
final class Agenda
{
    /** Les services passés restent visibles deux mois. */
    private const DEPUIS = '-2 months';
    private const DUREE_SANS_FIN = 'PT2H';
    private const FUSEAU = 'Europe/Paris';

    public function __construct(
        #[Autowire('%kernel.secret%')] private readonly string $secret,
        private readonly EntityManagerInterface $em,
        private readonly UrlGeneratorInterface $urls,
        private readonly ClockInterface $horloge,
    ) {
    }

    public function jeton(\App\Entity\Person $personne): string
    {
        $signature = hash_hmac('sha256', sprintf('agenda:%d:%d', $personne->getId(), $personne->getCalendarVersion()), $this->secret, true);

        return rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    /** L'adresse https du flux. */
    public function adresse(\App\Entity\Person $personne): string
    {
        return $this->urls->generate('agenda', ['id' => $personne->getId(), 'jeton' => $this->jeton($personne)], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /** Pour l'iPhone, le Mac et Outlook : le lien ouvre l'abonnement. */
    public function adresseWebcal(\App\Entity\Person $personne): string
    {
        return (string) preg_replace('#^https?://#', 'webcal://', $this->adresse($personne));
    }

    public function adresseGoogle(\App\Entity\Person $personne): string
    {
        return 'https://calendar.google.com/calendar/render?cid='.rawurlencode($this->adresseWebcal($personne));
    }

    /** @return array{https: string, webcal: string, google: string} */
    public function liens(\App\Entity\Person $personne): array
    {
        return ['https' => $this->adresse($personne), 'webcal' => $this->adresseWebcal($personne), 'google' => $this->adresseGoogle($personne)];
    }

    public function trouver(int $id, string $jeton): ?\App\Entity\Person
    {
        $personne = $this->em->find(\App\Entity\Person::class, $id);

        return null !== $personne && hash_equals($this->jeton($personne), $jeton) ? $personne : null;
    }

    /** Le flux iCal (RFC 5545) des services de la personne. */
    public function ics(\App\Entity\Person $personne): string
    {
        $maintenant = $this->horloge->now()->setTimezone(new \DateTimeZone('UTC'));
        $lignes = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//germ//Planning des services//FR',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:Mes services (germ)',
            'X-WR-TIMEZONE:'.self::FUSEAU,
            'REFRESH-INTERVAL;VALUE=DURATION:PT6H',
            'X-PUBLISHED-TTL:PT6H',
            ...self::fuseau(),
        ];
        $hote = (string) parse_url($this->urls->generate('presentation', [], UrlGeneratorInterface::ABSOLUTE_URL), \PHP_URL_HOST);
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
                $debut = new \DateTimeImmutable($date->format('Y-m-d').' '.sprintf('%02d:%02d', $hm[1], $hm[2]), new \DateTimeZone(self::FUSEAU));
                $evt[] = 'DTSTART;TZID='.self::FUSEAU.':'.$debut->format('Ymd\THis');
                $evt[] = 'DTEND;TZID='.self::FUSEAU.':'.$debut->add(new \DateInterval(self::DUREE_SANS_FIN))->format('Ymd\THis');
            } else {
                $evt[] = 'DTSTART;VALUE=DATE:'.$date->format('Ymd');
                $evt[] = 'DTEND;VALUE=DATE:'.$date->modify('+1 day')->format('Ymd');
                $evt[] = 'TRANSP:TRANSPARENT';
            }
            $confirme = Statut::Confirme === $service->getStatus();
            $evt[] = 'SUMMARY:'.self::texte(sprintf('%s · %s', $service->getDuty()->getLabel(), $evenement->getLabel()));
            $evt[] = 'LOCATION:'.self::texte($evenement->getVenue()->getName());
            $evt[] = 'DESCRIPTION:'.self::texte(sprintf("%s : %s.\nTu ne peux pas venir ? Dis-le à l’assistant du planning, ou sur ta page de services.", $service->getDuty()->getLabel(), $confirme ? 'confirmé' : 'pas encore confirmé'));
            $evt[] = 'STATUS:'.($confirme ? 'CONFIRMED' : 'TENTATIVE');
            $evt[] = 'END:VEVENT';
            array_push($lignes, ...$evt);
        }
        $lignes[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::plier(...), $lignes))."\r\n";
    }

    /** @return list<\App\Entity\Assignment> sauf ceux dont la personne s'est désistée */
    private function services(\App\Entity\Person $personne): array
    {
        $depuis = new \DateTimeImmutable($this->horloge->now()->setTimezone(new \DateTimeZone(self::FUSEAU))->modify(self::DEPUIS)->format('Y-m-d'));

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
            ->setParameter('refuse', Statut::Refuse)
            ->orderBy('a.date', 'ASC')
            ->addOrderBy('a.position', 'ASC')
            ->getQuery()->getResult();
    }

    private static function texte(string $texte): string
    {
        return strtr($texte, ['\\' => '\\\\', ';' => '\;', ',' => '\,', "\r\n" => '\n', "\n" => '\n']);
    }

    /** Lignes de 75 octets au plus, sans couper un caractère. */
    private static function plier(string $ligne): string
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
    private static function fuseau(): array
    {
        return [
            'BEGIN:VTIMEZONE',
            'TZID:'.self::FUSEAU,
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
