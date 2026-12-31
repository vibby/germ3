<?php

namespace App\Tests\Controller;

use App\Entity\Person;
use App\Entity\AvailabilityResponse;
use App\Planning\Availability\Availabilities;
use App\Planning\Quarter\QuarterPeriod;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class DisponibilitesTest extends WebTestCase
{
    use BaseVide;
    use Connexion;


    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private QuarterPeriod $periode;
    private \App\Entity\Person $iris;

    protected function setUp(): void
    {
        // La page personnelle ne dépend pas de la session : on ouvre celle d'un responsable pour le suivi.
        $this->client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        static::getContainer()->get('cache.app')->clear();
        $this->periode = QuarterPeriod::nextAfter(new \DateTimeImmutable());
        $this->iris = new \App\Entity\Person('IRIS');
        $this->em->persist($this->iris);
        $this->em->persist(new \App\Entity\Person('MARC'));
        $this->em->flush();
    }

    private function suivi(): string
    {
        return '/trimestres/'.$this->periode->code().'/disponibilites';
    }

    /** Crée un lien depuis la page de suivi et renvoie son adresse, relative. */
    private function creerLien(): string
    {
        $crawler = $this->client->request('GET', $this->suivi());
        $form = $crawler->filter('tr[data-personne="'.$this->iris->getId().'"]')->selectButton('Créer un lien')->form();
        $this->client->submit($form);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'Lien personnel de Iris');
        preg_match('#http://localhost(/disponibilites/[A-Za-z0-9_-]{43})#', $crawler->filter('.g-flash input')->attr('value'), $m);
        self::assertNotEmpty($m, 'L’adresse du lien est affichée une fois.');

        return $m[1];
    }

    public function testRepondreParLeLienPersonnel(): void
    {
        $adresse = $this->creerLien();
        $samedis = $this->periode->saturdays();

        $this->client->restart();
        $crawler = $this->client->request('GET', $adresse);
        self::assertResponseIsSuccessful();
        self::assertSame('no-referrer', $this->client->getResponse()->headers->get('Referrer-Policy'));
        self::assertStringContainsString('noindex', (string) $this->client->getResponse()->headers->get('X-Robots-Tag'));
        self::assertSelectorTextContains('h1', 'Tes disponibilités');
        self::assertSelectorTextContains('#bandeau', 'Bonjour Iris');
        self::assertStringNotContainsString('Marc', $crawler->filter('main')->text(), 'Rien sur les autres bénévoles.');
        self::assertCount(\count($samedis), $crawler->filter('fieldset[data-samedi]'), 'Trois choix par samedi.');
        self::assertCount(\count($samedis), $crawler->filter('input[value="oui"][checked]'), 'Disponible partout par défaut.');

        // Pas disponible les deux premiers samedis, ne sait pas encore le troisième.
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['reponse['.$samedis[0].']']->select('non');
        $form['reponse['.$samedis[1].']']->select('non');
        $form['reponse['.$samedis[2].']']->select('peut_etre');
        $this->client->submit($form);
        self::assertResponseRedirects($adresse.'?enregistre=1', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('#merci', 'C’est enregistré');
        self::assertCount(\count($samedis) - 3, $crawler->filter('input[value="oui"][checked]'));
        self::assertCount(2, $crawler->filter('input[value="non"][checked]'));
        self::assertSame($samedis[2], $crawler->filter('input[value="peut_etre"][checked]')->closest('fieldset')->attr('data-samedi'));

        $disponibilites = static::getContainer()->get(Availabilities::class);
        self::assertFalse($disponibilites->isAvailable($this->iris, $samedis[0]));
        self::assertTrue($disponibilites->isAvailable($this->iris, $samedis[2]), 'Pas sûr : pas exclu.');
        self::assertTrue($disponibilites->response($this->iris, $this->periode)->isUncertain($samedis[2]));
        self::assertTrue($disponibilites->isAvailable($this->iris, $samedis[3]));

        // Côté responsables.
        self::connecter($this->client);
        $crawler = $this->client->request('GET', $this->suivi());
        self::assertSelectorTextContains('main', '1 sur 2 ont répondu');
        self::assertStringContainsString('pas de réponse', $crawler->filter('tr[data-personne]')->eq(1)->text(), 'Marc');
        self::assertStringContainsString('1 disponible sur 2', $crawler->filter('main li:not(.c-breadcrumbs__list-item)')->eq(0)->text());
        self::assertStringContainsString('1 disponible sur 2, 1 pas encore sûr', $crawler->filter('main li:not(.c-breadcrumbs__list-item)')->eq(2)->text());
        self::assertStringContainsString('2 disponibles sur 2', $crawler->filter('main li:not(.c-breadcrumbs__list-item)')->eq(3)->text());
    }

    public function testSansReponseOnEstDisponible(): void
    {
        self::assertTrue(static::getContainer()->get(Availabilities::class)->isAvailable($this->iris, $this->periode->saturdays()[0]));
    }

    public function testUnLienRevoqueOuInconnuNeMarchePas(): void
    {
        $adresse = $this->creerLien();
        $crawler = $this->client->request('GET', $this->suivi());
        $this->client->submit($crawler->filter('tr[data-personne="'.$this->iris->getId().'"]')->selectButton('Révoquer')->form());

        $this->client->restart();
        $this->client->request('GET', $adresse);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'Ce lien ne fonctionne plus');

        $this->client->request('GET', '/disponibilites/pas-un-jeton');
        self::assertResponseStatusCodeSame(404);
    }

    public function testUnLienExpireNeMarchePas(): void
    {
        $jeton = static::getContainer()->get(Availabilities::class)->createLink($this->iris, new QuarterPeriod(2020, 1));
        $this->client->request('GET', '/disponibilites/'.$jeton);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTropDEssaisSontBloques(): void
    {
        $jeton = static::getContainer()->get(Availabilities::class)->createLink($this->iris, $this->periode);
        for ($i = 0; $i < 30; ++$i) {
            $this->client->request('GET', '/disponibilites/'.str_repeat('a', 43));
        }
        $this->client->request('GET', '/disponibilites/'.$jeton);
        self::assertResponseStatusCodeSame(429);
    }

    public function testLaPurgeEffaceLesTrimestresFinisDepuisUnAn(): void
    {
        $disponibilites = static::getContainer()->get(Availabilities::class);
        $disponibilites->createLink($this->iris, new QuarterPeriod(2020, 1));
        $disponibilites->answer($this->iris, new QuarterPeriod(2020, 1), []);
        $disponibilites->answer($this->iris, $this->periode, []);

        self::assertSame(2, $disponibilites->deleteOld());
        self::assertSame(1, $this->em->getRepository(\App\Entity\AvailabilityResponse::class)->count([]));
    }
}
