<?php

namespace App\Tests\Controller;

use App\Calendar\Calendar;
use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Messaging\PersonalSpace;
use App\Planning\Status;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class AgendaTest extends WebTestCase
{
    use BaseVide;
    use ClockSensitiveTrait;
    use Connexion;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private \App\Entity\Person $iris;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        static::getContainer()->get('cache.app')->clear();
        static::getContainer()->get('cache.rate_limiter')->clear();
        self::mockTime('2027-01-10 12:00');

        $this->iris = new \App\Entity\Person('IRIS');
        $this->iris->setPhone('+33639980001');
        $this->em->persist($this->iris);
        $duties = $this->em->getRepository(\App\Entity\Duty::class)->findBy([], ['id' => 'ASC']);
        $withTime = $duties[0];
        $event = $withTime->getEvent();
        $event->update('Culte du samedi matin', $event->getVenue(), 0, '10:30', $event->getRank());
        $programme = new \App\Entity\Event('Programme, sans heure', $event->getVenue(), 0, null, 99);
        $this->em->persist($programme);
        $withoutTime = new \App\Entity\Duty($programme, 'programme-test', $withTime->getRole(), 'Programme test');
        $this->em->persist($withoutTime);
        $quarter = new \App\Entity\Quarter('T1', 'sheet-de-test-0000000000');
        $quarter->setSaturdays(['2026-10-03', '2027-01-16', '2027-01-23', '2027-07-03']);
        $this->em->persist($quarter);
        foreach ([['2026-10-03', $withTime, Status::Confirmed], ['2027-01-16', $withTime, Status::Confirmed], ['2027-01-23', $withoutTime, Status::Planned], ['2027-07-03', $withTime, Status::Refused]] as [$day, $duty, $status]) {
            $slot = new \App\Entity\Assignment($quarter, new \DateTimeImmutable($day), $duty, 0);
            $slot->assign($this->iris, 'IRIS', \App\Entity\Assignment::BY_SHEET, $status);
            $this->em->persist($slot);
        }
        $this->em->flush();
    }

    private function calendar(): Calendar
    {
        return static::getContainer()->get(Calendar::class);
    }

    public function testLeFluxContientSesServicesAVenir(): void
    {
        $address = $this->calendar()->url($this->iris);
        self::assertMatchesRegularExpression('#^http://localhost/agenda/\d+/[A-Za-z0-9_-]{43}\.ics$#', $address);
        $this->client->request('GET', $address);
        self::assertResponseIsSuccessful();
        self::assertSame('text/calendar; charset=utf-8', $this->client->getResponse()->headers->get('Content-Type'));
        $ics = (string) $this->client->getResponse()->getContent();

        self::assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $ics);
        self::assertStringEndsWith("END:VCALENDAR\r\n", $ics);
        self::assertSame(2, substr_count($ics, 'BEGIN:VEVENT'), 'Ni le service trop ancien, ni celui dont elle s’est désistée.');
        // À l'heure de Paris, deux heures.
        self::assertStringContainsString("DTSTART;TZID=Europe/Paris:20270116T103000\r\nDTEND;TZID=Europe/Paris:20270116T123000", $ics);
        self::assertStringContainsString('STATUS:CONFIRMED', $ics);
        self::assertStringContainsString('Culte du samedi matin', $ics);
        // Sans heure : toute la journée, pas encore confirmé.
        self::assertStringContainsString("DTSTART;VALUE=DATE:20270123\r\nDTEND;VALUE=DATE:20270124", $ics);
        self::assertStringContainsString('STATUS:TENTATIVE', $ics);
        self::assertStringContainsString('Programme\, sans heure', $ics, 'Virgule échappée.');
        self::assertStringNotContainsString('20261003', $ics);
        self::assertStringNotContainsString('20270703', $ics);
        foreach (explode("\r\n", $ics) as $row) {
            self::assertLessThanOrEqual(75, \strlen($row), $row);
        }
    }

    public function testUnLienFauxOuRenouveleNeMarchePas(): void
    {
        $address = $this->calendar()->url($this->iris);
        $this->client->request('GET', preg_replace('#/[A-Za-z0-9_-]{43}\.ics$#', '/'.str_repeat('a', 43).'.ics', $address));
        self::assertResponseStatusCodeSame(404);
        // Le jeton d'une personne ne vaut pas pour une autre.
        $other = new \App\Entity\Person('JULES');
        $this->em->persist($other);
        $this->em->flush();
        $this->client->request('GET', str_replace('/agenda/'.$this->iris->getId().'/', '/agenda/'.$other->getId().'/', $address));
        self::assertResponseStatusCodeSame(404);

        // Après une requête, Doctrine repart d'un gestionnaire neuf : on relit la personne.
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $iris = $em->find(\App\Entity\Person::class, $this->iris->getId());
        $iris->renewCalendar();
        $em->flush();
        $this->client->request('GET', $address);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $this->calendar()->url($iris));
        self::assertResponseIsSuccessful();
    }

    public function testLaPageDeServicesDonneEtRenouvelleLeLien(): void
    {
        $page = static::getContainer()->get(PersonalSpace::class)->response($this->iris)['liens'][0]['adresse'];
        $crawler = $this->client->request('GET', $page);
        $https = $crawler->filter('#agenda input[readonly]')->attr('value');
        self::assertSame($this->calendar()->url($this->iris), $https);
        self::assertSame(str_replace('http://', 'webcal://', $https), $crawler->selectLink('iPhone, Mac ou Outlook')->attr('href'));
        self::assertSame('https://calendar.google.com/calendar/render?cid='.rawurlencode(str_replace('http://', 'webcal://', $https)), $crawler->selectLink('Ajouter à Google Agenda')->attr('href'));

        $this->client->submit($crawler->selectButton('crée un nouveau lien')->form());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('#merci', 'l’ancien ne marche plus');
        self::assertNotSame($https, $crawler->filter('#agenda input[readonly]')->attr('value'));
        $this->client->request('GET', $https);
        self::assertResponseStatusCodeSame(404);
    }

    public function testLaPageDeReglagesDonneAussiLeLien(): void
    {
        $tally = static::getContainer()->get(PersonalSpace::class)->response($this->iris)['liens'][1]['adresse'];
        self::assertStringContainsString('/mon-compte/', $tally);
        $crawler = $this->client->request('GET', $tally);
        self::assertResponseIsSuccessful();
        self::assertSame($this->calendar()->url($this->iris), $crawler->filter('#agenda input[readonly]')->attr('value'));

        // Le nouveau lien se crée aussi depuis cette page.
        $this->client->submit($crawler->selectButton('crée un nouveau lien')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('#merci', 'l’ancien ne marche plus');
        $this->client->request('GET', $crawler->filter('#agenda input[readonly]')->attr('value'));
        self::assertResponseStatusCodeSame(404);
    }

    public function testLaFicheDonneLeLienAuResponsable(): void
    {
        self::connect($this->client);
        $this->client->request('GET', '/personnes/'.$this->iris->getId());
        self::assertSelectorTextContains('#agenda', 'Agenda');
        self::assertSame($this->calendar()->url($this->iris), $this->client->getCrawler()->filter('section[aria-labelledby="agenda"] input')->attr('value'));
    }
}
