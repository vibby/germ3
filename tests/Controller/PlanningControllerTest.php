<?php

namespace App\Tests\Controller;

use App\Tests\Support\BaseVide;
use App\Tests\Support\FauxSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PlanningControllerTest extends WebTestCase
{
    use BaseVide;

    private const ADRESSE = 'https://docs.google.com/spreadsheets/d/sheet-de-test-0000000000/edit#gid=0';

    private function connecte(): KernelBrowser
    {
        $client = static::createClient([], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'germ']);
        // Garde le même conteneur, donc le même faux Sheet, d'une requête à l'autre.
        $client->disableReboot();
        $this->viderLaBase(static::getContainer()->get(EntityManagerInterface::class));
        static::getContainer()->get(FauxSheets::class)->fichiers['sheet-de-test-0000000000'] = FauxSheets::planning();

        return $client;
    }

    public function testAccueilDemandeUneConnexion(): void
    {
        $client = static::createClient();
        $client->request('GET', '/');

        self::assertResponseStatusCodeSame(401);
    }

    public function testMauvaisMotDePasseRefuse(): void
    {
        $client = static::createClient([], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'faux']);
        $client->request('GET', '/');

        self::assertResponseStatusCodeSame(401);
    }

    public function testSansTrimestreOnProposeDeRelierUnSheet(): void
    {
        $client = $this->connecte();
        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Planning');
        self::assertSelectorTextContains('main', 'Relier un Google Sheet');
    }

    public function testRelierUnSheetImporteEtAfficheLePlanning(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form([
            'libelle' => 'Janvier – mars 2027',
            'adresse' => self::ADRESSE,
        ]));
        self::assertResponseRedirects();
        $crawler = $client->followRedirect();

        self::assertSelectorTextContains('h1', 'Janvier – mars 2027');
        self::assertSelectorTextContains('.g-flash', 'Planning importé');
        self::assertCount(3, $crawler->filter('tbody tr'));
        $premiere = $crawler->filter('tbody tr')->first()->text();
        self::assertStringContainsString('Samedi 2 janv.', $premiere);
        self::assertStringContainsString('Iris', $premiere);
        self::assertStringContainsString('Gaspard', $premiere);
        // Le 9 janvier, une seule personne en projection : une place non pourvue.
        self::assertStringContainsString('Non pourvu', $crawler->filter('tbody tr')->eq(1)->text());
        self::assertStringContainsString('Sainte cène', $crawler->filter('tbody tr')->eq(2)->text());
    }

    public function testSynchroniserReprendLesModificationsDuSheet(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['libelle' => 'T1', 'adresse' => self::ADRESSE]));
        $crawler = $client->followRedirect();

        static::getContainer()->get(FauxSheets::class)->taper('sheet-de-test-0000000000', 'D8', "HUGO\nZOÉ");
        $client->submit($crawler->selectButton('Synchroniser')->form());
        $crawler = $client->followRedirect();

        self::assertSelectorTextContains('.g-flash', '1 changement(s) repris du Google Sheet. 1 point(s) à vérifier.');
        self::assertStringContainsString('« ZOÉ » ne correspond à personne', $crawler->filter('section')->text());

        $client->submit($crawler->selectButton('C’est vu')->form());
        $crawler = $client->followRedirect();
        self::assertSame(0, $crawler->filter('#a-traiter')->count());
    }

    public function testPreparerLeTrimestreSuivant(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['libelle' => 'T1', 'adresse' => self::ADRESSE]));
        $crawler = $client->followRedirect();

        $client->submit($crawler->selectButton('Préparer avril – juin 2027')->form());
        $crawler = $client->followRedirect();

        self::assertSelectorTextContains('h1', 'Avril – juin 2027');
        self::assertSelectorTextContains('.g-flash', 'est prêt');
        self::assertStringContainsString('Samedi 3 avr.', $crawler->filter('tbody tr')->first()->text());
        self::assertSelectorTextContains('main', 'Préparer juillet – septembre 2027');
    }

    public function testAdresseInvalideRefusee(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['libelle' => 'T1', 'adresse' => 'n’importe quoi']));
        $client->followRedirect();

        self::assertSelectorTextContains('.g-flash', 'l’adresse du Google Sheet');
    }
}
