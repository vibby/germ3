<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\Duty;
use App\Entity\Event;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Entity\Venue;
use App\Planning\Sync\Synchronizer;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeSheets;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EventsTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
    }

    private function event(string $label): ?Event
    {
        return $this->em->getRepository(Event::class)->findOneBy(['label' => $label]);
    }

    /** @param array<string, string> $fields */
    private function save(string $address, array $fields): void
    {
        $crawler = $this->client->request('GET', $address);
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), $fields);
    }

    public function testTheListLinksToEachEvent(): void
    {
        $crawler = $this->client->request('GET', '/fr/postes');
        $link = $crawler->filter('section[aria-labelledby=events] a:contains("Mercredi soir")');
        self::assertCount(1, $link);
        self::assertSame('/fr/evenements/'.Given::found($this->event('Mercredi soir'))->getId(), $link->attr('href'));
        self::assertSelectorExists('section[aria-labelledby=events] a[href="/fr/evenements/nouveau"]');
    }

    public function testAddAnEvent(): void
    {
        $brouzils = Given::found($this->em->getRepository(Venue::class)->findOneBy(['name' => 'Les Brouzils']));
        $this->save('/fr/evenements/nouveau', ['label' => 'Vendredi soir', 'venue' => (string) $brouzils->getId(), 'day' => '6', 'time' => '20:00', 'section' => 'VENDREDI*', 'order' => '7']);
        self::assertResponseRedirects('/fr/postes#events');
        $event = Given::found($this->event('Vendredi soir'));
        self::assertSame($brouzils->getId(), $event->getVenue()->getId());
        self::assertSame(6, $event->getDayOffset());
        self::assertSame('20:00', $event->getTime());
        self::assertSame('VENDREDI*', $event->getSection());
        self::assertSame('2027-01-08', $event->dateForSaturday('2027-01-02'));

        $this->client->followRedirect();
        self::assertSelectorTextContains('section[aria-labelledby=events]', 'vendredi · 20 h 00');
    }

    public function testWrongValuesAreRefused(): void
    {
        $address = '/fr/evenements/'.Given::found($this->event('Mercredi soir'))->getId();
        $this->save($address, ['label' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.g-alert, [role=alert], .is-error', 'nom de l’événement');

        $this->save($address, ['time' => '25:00']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', '19:30');
        $this->em->clear();
        self::assertSame('19:30', Given::found($this->event('Mercredi soir'))->getTime());
    }

    public function testRenamingKeepsTheSchedule(): void
    {
        $this->sync();
        $worship = Given::found($this->event('Culte du samedi matin'));
        $before = $this->em->getRepository(Assignment::class)->count([]);
        self::assertGreaterThan(0, $before);

        $this->save('/fr/evenements/'.$worship->getId(), ['label' => 'Culte']);
        self::assertResponseRedirects('/fr/postes#events');
        $this->em->clear();
        self::assertNotNull($this->event('Culte'));
        self::assertSame($before, $this->em->getRepository(Assignment::class)->count([]));
    }

    public function testMovingTheDayRereadsItsPositions(): void
    {
        $this->sync();
        $worship = Given::found($this->event('Culte du samedi matin'));
        $duties = $this->em->getRepository(Duty::class)->findBy(['event' => $worship]);
        self::assertNotEmpty($duties);

        $this->save('/fr/evenements/'.$worship->getId(), ['day' => '1']);
        self::assertResponseRedirects('/fr/postes#events');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Synchronisez le trimestre');
        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(Assignment::class)->count(['duty' => array_map(fn (Duty $d) => $d->getId(), $duties)]));

        // The next sync reads them again, on the Sunday.
        $this->sync();
        $dates = array_map(fn (Assignment $a) => $a->getDate()->format('N'), $this->em->getRepository(Assignment::class)->findBy(['duty' => array_map(fn (Duty $d) => $d->getId(), $duties)]));
        self::assertNotEmpty($dates);
        self::assertSame(['7'], array_values(array_unique($dates)));
    }

    public function testAnEventWithPositionsIsNotDeleted(): void
    {
        $worship = Given::found($this->event('Culte du samedi matin'));
        $this->client->request('GET', '/fr/evenements/'.$worship->getId());
        self::assertSelectorNotExists('#event-delete');
        self::assertSelectorExists('section[aria-labelledby=positions] a[href^="/fr/postes/"]');

        // Emptied while its page was open, then given a position again: refused all the same.
        $nantes = Given::found($this->em->getRepository(Venue::class)->findOneBy(['name' => 'Nantes']));
        $this->em->persist($other = new Event('Autre', $nantes, 0, null, 9));
        $this->em->flush();
        $crawler = $this->client->request('GET', '/fr/evenements/'.$other->getId());
        $form = $crawler->filter('#event-delete')->form();
        $this->em->clear();
        Given::first($this->em->getRepository(Duty::class)->findBy(['event' => $worship->getId()]))->move(Given::found($this->event('Autre')));
        $this->em->flush();
        $this->client->submit($form);
        self::assertResponseRedirects('/fr/evenements/'.$other->getId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'a encore des postes');
        $this->em->clear();
        self::assertNotNull($this->event('Autre'));
    }

    public function testDeleteAnEventWithoutPositions(): void
    {
        $nantes = Given::found($this->em->getRepository(Venue::class)->findOneBy(['name' => 'Nantes']));
        $this->em->persist($empty = new Event('Vide', $nantes, 0, null, 9));
        $this->em->flush();

        $crawler = $this->client->request('GET', '/fr/evenements/'.$empty->getId());
        $this->client->submit($crawler->filter('#event-delete')->form());
        self::assertResponseRedirects('/fr/postes#events');
        $this->em->clear();
        self::assertNull($this->event('Vide'));
    }

    public function testInEnglish(): void
    {
        $this->client->request('GET', '/en/events/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Add an event');
    }

    private function sync(): void
    {
        $sheet = 'sheet-de-test-0000000000';
        static::getContainer()->get(FakeSheets::class)->files[$sheet] = FakeSheets::schedule();
        $quarter = $this->em->getRepository(Quarter::class)->findOneBy([]);
        if (null === $quarter) {
            $quarter = new Quarter('T1', $sheet);
            $this->em->persist($quarter);
            $this->knowVolunteers($this->em);
            $this->em->flush();
        }
        static::getContainer()->get(Synchronizer::class)->pull($quarter);
        self::assertGreaterThan(0, $this->em->getRepository(Person::class)->count([]));
    }
}
