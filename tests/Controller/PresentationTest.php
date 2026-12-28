<?php

namespace App\Tests\Controller;

use App\Confidentialite\Coordonnees;
use App\Tests\Support\BaseVide;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PresentationTest extends WebTestCase
{
    use BaseVide;

    public function testPagePubliqueAvecConnexionEtConfidentialite(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->viderLaBase(static::getContainer()->get(EntityManagerInterface::class));

        $crawler = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'planning des bénévoles');
        self::assertSelectorNotExists('nav');
        self::assertSelectorTextContains('footer', 'ASSOCIATION CULTURELLE ET SOCIALE ADVENTISTE ACSA - NANTES');
        self::assertSame('fENy5ixuH9TStwlHBMDsdhe_dX6Te4TlXfd0Qw4JA6Q', $crawler->filter('head meta[name="google-site-verification"]')->attr('content'));
        self::assertSame('/planning', $crawler->selectLink('Se connecter')->attr('href'));
        self::assertCount(0, $crawler->selectLink('Politique de confidentialité'), 'Pas de lien vers une page encore vide.');

        static::getContainer()->get(Coordonnees::class)->enregistrer('Église de test', 'contact@example.org', '1 rue de l’Exemple, 44000 Nantes');
        $crawler = $client->request('GET', '/');
        self::assertSame('/confidentialite', $crawler->selectLink('Politique de confidentialité')->attr('href'));
        self::assertStringNotContainsString('à personne', $crawler->filter('main, body')->first()->text(), 'Les données Google vont aux prestataires cités dans la politique.');
        self::assertSame('/confidentialite#google', $crawler->selectLink('politique de confidentialité')->attr('href'));

        $client->request('GET', '/planning');
        self::assertResponseRedirects('/connexion', null, 'Se connecter demande le mot de passe.');
    }
}
