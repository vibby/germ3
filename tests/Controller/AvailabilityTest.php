<?php

namespace App\Tests\Controller;

use App\Entity\AvailabilityResponse;
use App\Entity\Person;
use App\Planning\Availability\Availabilities;
use App\Planning\Quarter\QuarterPeriod;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AvailabilityTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private QuarterPeriod $period;
    private Person $iris;

    protected function setUp(): void
    {
        // The personal page does not depend on the session: a coordinator's is opened for the follow-up.
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        static::getContainer()->get('cache.app')->clear();
        $this->period = QuarterPeriod::nextAfter(new \DateTimeImmutable());
        $this->iris = new Person('IRIS');
        $this->em->persist($this->iris);
        $this->em->persist(new Person('MARC'));
        $this->em->flush();
    }

    private function tracking(): string
    {
        return '/fr/trimestres/'.$this->period->code().'/disponibilites';
    }

    /** Creates a link from the follow-up page and returns its relative address. */
    private function createLink(): string
    {
        $crawler = $this->client->request('GET', $this->tracking());
        $form = $crawler->filter('tr[data-person="'.$this->iris->getId().'"]')->selectButton('Créer un lien')->form();
        $this->client->submit($form);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'Lien personnel de Iris');
        preg_match('#http://localhost(/fr/disponibilites/[A-Za-z0-9_-]{43})#', Given::found($crawler->filter('.g-flash input')->attr('value')), $m);
        self::assertNotEmpty($m, 'L’adresse du lien est affichée une fois.');

        return $m[1];
    }

    public function testAnswerThroughThePersonalLink(): void
    {
        $address = $this->createLink();
        $saturdays = $this->period->saturdays();

        $this->client->restart();
        $crawler = $this->client->request('GET', $address);
        self::assertResponseIsSuccessful();
        self::assertSame('no-referrer', $this->client->getResponse()->headers->get('Referrer-Policy'));
        self::assertStringContainsString('noindex', (string) $this->client->getResponse()->headers->get('X-Robots-Tag'));
        self::assertSelectorTextContains('h1', 'Tes disponibilités');
        self::assertSelectorTextContains('#banner', 'Bonjour Iris');
        self::assertStringNotContainsString('Marc', $crawler->filter('main')->text(), 'Rien sur les autres bénévoles.');
        self::assertCount(\count($saturdays), $crawler->filter('fieldset[data-saturday]'), 'Trois choix par samedi.');
        self::assertCount(\count($saturdays), $crawler->filter('input[value="oui"][checked]'), 'Disponible partout par défaut.');

        // Not available the first two Saturdays, does not know yet for the third.
        $form = $crawler->selectButton('Enregistrer')->form();
        Given::choice($form, 'response['.$saturdays[0].']')->select('non');
        Given::choice($form, 'response['.$saturdays[1].']')->select('non');
        Given::choice($form, 'response['.$saturdays[2].']')->select('peut_etre');
        $this->client->submit($form);
        self::assertResponseRedirects($address.'?saved=1', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('#thanks', 'C’est enregistré');
        self::assertCount(\count($saturdays) - 3, $crawler->filter('input[value="oui"][checked]'));
        self::assertCount(2, $crawler->filter('input[value="non"][checked]'));
        self::assertSame($saturdays[2], Given::found($crawler->filter('input[value="peut_etre"][checked]')->closest('fieldset'))->attr('data-saturday'));

        $availabilities = static::getContainer()->get(Availabilities::class);
        self::assertFalse($availabilities->isAvailable($this->iris, $saturdays[0]));
        self::assertTrue($availabilities->isAvailable($this->iris, $saturdays[2]), 'Pas sûr : pas exclu.');
        self::assertTrue(Given::found($availabilities->response($this->iris, $this->period))->isUncertain($saturdays[2]));
        self::assertTrue($availabilities->isAvailable($this->iris, $saturdays[3]));

        // On the coordinators' side.
        self::connect($this->client);
        $crawler = $this->client->request('GET', $this->tracking());
        self::assertSelectorTextContains('main', '1 sur 2 ont répondu');
        self::assertStringContainsString('pas de réponse', $crawler->filter('tr[data-person]')->eq(1)->text(), 'Marc');
        self::assertStringContainsString('1 disponible sur 2', $crawler->filter('main li:not(.c-breadcrumbs__list-item)')->eq(0)->text());
        self::assertStringContainsString('1 disponible sur 2, 1 pas encore sûr', $crawler->filter('main li:not(.c-breadcrumbs__list-item)')->eq(2)->text());
        self::assertStringContainsString('2 disponibles sur 2', $crawler->filter('main li:not(.c-breadcrumbs__list-item)')->eq(3)->text());
    }

    public function testWithoutAnAnswerOneIsAvailable(): void
    {
        self::assertTrue(static::getContainer()->get(Availabilities::class)->isAvailable($this->iris, $this->period->saturdays()[0]));
    }

    public function testARevokedOrUnknownLinkDoesNotWork(): void
    {
        $address = $this->createLink();
        $crawler = $this->client->request('GET', $this->tracking());
        $this->client->submit($crawler->filter('tr[data-person="'.$this->iris->getId().'"]')->selectButton('Révoquer')->form());

        $this->client->restart();
        $this->client->request('GET', $address);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'Ce lien ne fonctionne plus');

        $this->client->request('GET', '/fr/disponibilites/pas-un-jeton');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnExpiredLinkDoesNotWork(): void
    {
        $token = static::getContainer()->get(Availabilities::class)->createLink($this->iris, new QuarterPeriod(2020, 1));
        $this->client->request('GET', '/fr/disponibilites/'.$token);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTooManyAttemptsAreBlocked(): void
    {
        $token = static::getContainer()->get(Availabilities::class)->createLink($this->iris, $this->period);
        for ($i = 0; $i < 30; ++$i) {
            $this->client->request('GET', '/fr/disponibilites/'.str_repeat('a', 43));
        }
        $this->client->request('GET', '/fr/disponibilites/'.$token);
        self::assertResponseStatusCodeSame(429);
    }

    public function testThePurgeErasesQuartersEndedForAYear(): void
    {
        $availabilities = static::getContainer()->get(Availabilities::class);
        $availabilities->createLink($this->iris, new QuarterPeriod(2020, 1));
        $availabilities->answer($this->iris, new QuarterPeriod(2020, 1), []);
        $availabilities->answer($this->iris, $this->period, []);

        self::assertSame(2, $availabilities->deleteOld());
        self::assertSame(1, $this->em->getRepository(AvailabilityResponse::class)->count([]));
    }
}
