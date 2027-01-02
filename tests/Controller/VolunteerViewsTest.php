<?php

namespace App\Tests\Controller;

use App\Entity\Alert;
use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Entity\SentMessage;
use App\Messaging\PersonalLinks;
use App\Planning\Availability\Availabilities;
use App\Planning\Cycle\QuarterCycle;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeSheets;
use App\Tests\Support\FakeWhatsapp;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use App\Whatsapp\WhatsappSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * What the coordinators and the volunteers see around the schedule: the balance of the services,
 * who answers, the schedule to print and to share, exchanges between volunteers, and the thanks
 * at the end of the quarter.
 */
final class VolunteerViewsTest extends WebTestCase
{
    use EmptyDatabase;
    use ClockSensitiveTrait;
    use Login;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FakeSheets $sheets;
    private FakeWhatsapp $whatsapp;
    private Quarter $quarter;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        self::mockTime('2027-01-03 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->sheets = $c->get(FakeSheets::class);
        $this->sheets->outage = null;
        $this->whatsapp = $c->get(FakeWhatsapp::class);
        $this->whatsapp->messages = $this->whatsapp->texts = $this->whatsapp->links = [];
        $this->whatsapp->refused = null;
        $c->get(WhatsappSettings::class)->save('123456', 'jeton', 'rappel_planning', '654321');

        $sound = Given::found($this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'sonorisation']));
        $video = Given::found($this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'video']));
        foreach (['IRIS' => [$sound, '+33639980001'], 'JULES' => [$sound, '+33639980002'], 'KARL' => [$sound, null], 'OLGA' => [$video, '+33639980007']] as $name => [$duty, $phone]) {
            $person = new Person($name);
            $person->setRoles([$duty->getRole()]);
            $person->setPhone($phone);
            $person->giveWhatsappConsent(true);
            $this->em->persist($person);
        }
        $this->em->flush();
        $this->quarter = $c->get(QuarterGenerator::class)->generateBlank(new QuarterPeriod(2027, 1));
        // Sound: Iris on 9, 23, 30 January and 6 February, Jules on 16 January.
        foreach (['D9' => 'IRIS', 'E9' => 'JULES', 'F9' => 'IRIS', 'G9' => 'IRIS', 'H9' => 'IRIS'] as $cell => $name) {
            $this->sheets->type($this->quarter->getSpreadsheetId(), $cell, $name);
        }
        $c->get(Synchronizer::class)->pull($this->quarter);
    }

    private function person(string $name): Person
    {
        return Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => $name]));
    }

    private function slot(string $date): Assignment
    {
        $this->em->clear();

        return Given::found($this->em->getRepository(Assignment::class)->findOneBy(['date' => new \DateTimeImmutable($date), 'position' => 0]));
    }

    public function testTheBalanceShowsWhoCarriesTooMuchAndWhoIsNeverCalled(): void
    {
        $crawler = $this->client->request('GET', '/fr/planning/repartition');
        self::assertResponseIsSuccessful();
        self::assertSame(['Iris beaucoup', 'Jules', 'Karl jamais appelé', 'Olga jamais appelé'], $crawler->filter('#balance tbody th')->each(fn ($n) => trim(Given::found(preg_replace('/\s+/', ' ', $n->text())))));
        self::assertSame('4', $crawler->filter('#balance tbody tr')->first()->filter('td')->first()->text());
        self::assertStringContainsString('1 personne porte beaucoup plus que les autres. 2 personnes disponibles n’ont aucun service.', $crawler->filter('#summary')->text());
        // Without an answer, the available Saturdays are not known.
        self::assertStringContainsString('pas de réponse', $crawler->filter('#balance tbody tr')->first()->text());

        // A Saturday given up does not count.
        $iris = $this->slot('2027-01-09');
        $iris->assign($iris->getPerson(), 'IRIS', Assignment::BY_AGENT, Status::Refused);
        $this->em->flush();
        $crawler = $this->client->request('GET', '/fr/planning/repartition');
        self::assertSame('3', $crawler->filter('#balance tbody tr')->first()->filter('td')->first()->text());
    }

    public function testTheCoordinatorSeesWhoDoesNotAnswer(): void
    {
        $availabilities = static::getContainer()->get(Availabilities::class);
        // Iris was asked twice and never answered; Jules answered.
        $availabilities->createLink($this->person('IRIS'), new QuarterPeriod(2027, 1));
        $availabilities->createLink($this->person('IRIS'), new QuarterPeriod(2027, 2));
        $availabilities->createLink($this->person('JULES'), new QuarterPeriod(2027, 2));
        $availabilities->answer($this->person('JULES'), new QuarterPeriod(2027, 2), (new QuarterPeriod(2027, 2))->saturdays());
        $failed = new SentMessage($this->person('OLGA'), new \DateTimeImmutable('2027-01-02'), 'Rappel');
        $failed->failed('Numéro invalide');
        $this->em->persist($failed);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/fr/planning/reponses');
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('#responses tbody tr');
        // First those who cannot be reached, then the silent ones.
        self::assertSame(['Karl', 'Olga', 'Iris', 'Jules'], $rows->filter('th')->each(fn ($n) => $n->text()));
        self::assertStringContainsString('injoignable : WhatsApp sans numéro', $rows->eq(0)->text());
        self::assertStringContainsString('Dernier message non remis le', $rows->eq(1)->text());
        self::assertStringContainsString('Numéro invalide', $rows->eq(1)->text());
        self::assertStringContainsString('0 répondue(s) sur 2', $rows->eq(2)->text());
        self::assertStringContainsString('pas de réponse aux deux dernières', $rows->eq(2)->text());
        self::assertStringContainsString('1 répondue(s) sur 1', $rows->eq(3)->text());
    }

    public function testTheScheduleCanBePrintedAndSharedWithFirstNamesOnly(): void
    {
        $crawler = $this->client->request('GET', '/fr/planning/imprimer?quarter='.$this->quarter->getId().'&month=2027-01');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Janvier 2027');
        self::assertCount(5, $crawler->filter('.g-print-table tbody tr'));
        self::assertStringContainsString('Iris', $crawler->filter('.g-print-table tbody tr')->eq(1)->text());
        self::assertStringNotContainsString('IRIS', $crawler->filter('.g-print-table')->text());

        // The link to share, shown once.
        $crawler = $this->client->submit($crawler->selectButton('Créer le lien')->form());
        $link = (string) $crawler->filter('#new-public-link')->attr('value');
        self::assertMatchesRegularExpression('#^http://localhost/fr/planning-partage/[A-Za-z0-9_-]{32}$#', $link);

        $this->client->getCookieJar()->clear();
        $this->client->restart();
        $crawler = $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSame('noindex, nofollow', $this->client->getResponse()->headers->get('X-Robots-Tag'));
        self::assertSelectorTextContains('h1', 'Janvier – mars 2027');
        self::assertStringContainsString('Jules', $crawler->filter('.g-print-table')->text());
        // Nothing else than first names: no phone, no link to the rest of the site.
        self::assertStringNotContainsString('+336', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', str_replace('/fr/planning-partage/', '/en/shared-schedule/', $link));
        self::assertSelectorTextContains('.g-print-table thead', 'Week of');

        // Stopped, the link no longer opens anything.
        self::connect($this->client);
        $crawler = $this->client->request('GET', '/fr/planning/imprimer');
        $this->client->submit($crawler->selectButton('Arrêter le partage')->form());
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTwoVolunteersExchangeTheirServices(): void
    {
        $links = static::getContainer()->get(PersonalLinks::class);
        $this->client->getCookieJar()->clear();
        $this->client->restart();

        // Iris offers Jules to exchange her 9 January against his 16 January.
        $crawler = $this->client->request('GET', '/fr/mes-services/'.$links->token($this->person('IRIS')));
        self::assertResponseIsSuccessful();
        $first = $crawler->filter('[data-service]')->first();
        self::assertSame(['Jules : samedi 16 janv. (sonorisation)'], $first->filter('.g-choice')->each(fn ($n) => trim($n->text())));
        $this->client->submit($first->selectButton('Proposer l’échange')->form());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('#thanks', 'Échange proposé à Jules');
        self::assertStringContainsString('en attente de réponse', $crawler->filter('[data-service]')->first()->text());
        [$number, $template, , $values] = Given::last($this->whatsapp->messages);
        self::assertSame(['+33639980002', 'proposition_echange'], [$number, $template]);
        self::assertSame(['Jules', 'Iris', 'samedi 9 janv. (sonorisation)', 'samedi 16 janv. (sonorisation)'], $values);

        // The button of the message opens Jules's page, where the offer waits.
        $crawler = $this->client->request('GET', '/fr/mes-services/'.Given::last($this->whatsapp->links));
        self::assertStringContainsString('Iris te propose son service du samedi 9 janv. (sonorisation) contre le tien, samedi 16 janv. (sonorisation).', $crawler->filter('#swaps')->text());
        $this->client->submit($crawler->filter('#swaps')->selectButton('Accepter l’échange')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('#thanks', 'Échange fait');

        // Both services changed hands, in germ and in the Google Sheet.
        self::assertSame(['JULES', Status::Confirmed], [$this->slot('2027-01-09')->getPerson()?->getName(), $this->slot('2027-01-09')->getStatus()]);
        self::assertSame(['IRIS', Status::Confirmed], [$this->slot('2027-01-16')->getPerson()?->getName(), $this->slot('2027-01-16')->getStatus()]);
        $written = array_column(array_slice($this->sheets->writes, -2), 2, 1);
        self::assertSame(['D9' => 'JULES', 'E9' => 'IRIS'], $written);
        // The coordinator is told, Iris too.
        $alert = Given::found($this->em->getRepository(Alert::class)->findOneBy([], ['id' => 'DESC']));
        self::assertSame('Iris et Jules ont échangé leurs services : Jules prend le samedi 9 janv. (sonorisation), Iris prend le samedi 16 janv. (sonorisation).', $alert->getMessage());
        self::assertSame(['+33639980001', 'Jules a accepté l’échange : tu es maintenant au planning le samedi 16 janv. (sonorisation).'], Given::last($this->whatsapp->texts));
        // In the history: both slots, changed by Jules, who accepted.
        $history = \array_slice(static::getContainer()->get(\App\Repository\ScheduleChangeRepository::class)->latest(), 0, 2);
        self::assertSame([['swap', 'JULES'], ['swap', 'JULES']], array_map(fn (\App\Entity\ScheduleChange $c) => [$c->getChannel()->value, $c->getActor()], $history));
    }

    public function testAnExchangeCanBeRefusedOrCancelled(): void
    {
        $links = static::getContainer()->get(PersonalLinks::class);
        $this->client->getCookieJar()->clear();
        $this->client->restart();
        $irisPage = '/fr/mes-services/'.$links->token($this->person('IRIS'));
        $crawler = $this->client->request('GET', $irisPage);
        $this->client->submit($crawler->filter('[data-service]')->first()->selectButton('Proposer l’échange')->form());

        $crawler = $this->client->request('GET', '/fr/mes-services/'.$links->token($this->person('JULES')));
        $this->client->submit($crawler->filter('#swaps')->selectButton('Pas cette fois')->form());
        self::assertSame('IRIS', $this->slot('2027-01-09')->getPerson()?->getName());
        self::assertSame(['+33639980001', 'Jules ne peut pas échanger cette fois. Ton service du samedi 9 janv. (sonorisation) reste le tien.'], Given::last($this->whatsapp->texts));

        // Offered again, then cancelled by Iris: Jules no longer sees it.
        $crawler = $this->client->request('GET', $irisPage);
        $this->client->submit($crawler->filter('[data-service]')->first()->selectButton('Proposer l’échange')->form());
        $crawler = $this->client->request('GET', $irisPage);
        $this->client->submit($crawler->filter('[data-service]')->first()->selectButton('Annuler l’échange')->form());
        $crawler = $this->client->request('GET', '/fr/mes-services/'.$links->token($this->person('JULES')));
        self::assertCount(0, $crawler->filter('#swaps'));
    }

    public function testEveryoneWhoServedIsThankedAtTheEndOfTheQuarter(): void
    {
        $cycle = static::getContainer()->get(QuarterCycle::class);
        self::mockTime('2027-03-29 08:00');
        $cycle->launch('merci', new QuarterPeriod(2027, 2));

        // Iris (4 services) and Jules (1); Karl and Olga did not serve.
        self::assertSame([
            ['+33639980001', 'merci_trimestre', 'fr', ['Iris', 'janvier – mars 2027', '4 services']],
            ['+33639980002', 'merci_trimestre', 'fr', ['Jules', 'janvier – mars 2027', '1 service']],
        ], $this->whatsapp->messages);
        $step = array_values(array_filter($cycle->schedule(new QuarterPeriod(2027, 2)), fn ($s) => 'merci' === $s['code']))[0];
        self::assertSame('done', $step['state']);
        self::assertSame('2 personne(s) remerciée(s) pour le trimestre : 2 par WhatsApp.', $step['detail']);

        // Run again, nobody is thanked twice.
        $this->whatsapp->messages = [];
        static::getContainer()->get(\App\Planning\Cycle\Thanks::class)->run(new QuarterPeriod(2027, 2));
        self::assertSame([], $this->whatsapp->messages);
    }
}
