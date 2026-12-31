<?php

namespace App\Tests\Controller;

use App\Tests\Support\Connexion;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Mise en page ALPS en 7 colonnes : contenu, colonne du sabbat, tiroir de navigation, bandeau de page et pied.
 */
final class MiseEnPageTest extends WebTestCase
{
    use Connexion;

    public function testLesPagesDesResponsablesSuiventLaGrilleAlps(): void
    {
        $client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $crawler = $client->request('GET', '/personnes/nouvelle');
        self::assertResponseIsSuccessful();

        // Six colonnes de contenu, la septième pour le sabbat, avec le symbole qui mène à la page publique.
        self::assertCount(1, $crawler->filter('body.body > .l-wrap > .l-wrap__content > main#contenu'));
        self::assertCount(1, $crawler->filter('.l-wrap > .l-wrap__sabbath.l-sabbath a[href="/"] svg'));

        // Bandeau de page ALPS, puis le fil d'Ariane jusqu'à la page courante.
        self::assertCount(1, $crawler->filter('main .g-entete.c-page-header__simple h1'));
        self::assertCount(1, $crawler->filter('main .c-breadcrumbs a[href="/personnes"]'));
        self::assertCount(1, $crawler->filter('main .c-breadcrumbs [aria-current="page"]'));

        // Tiroir fermé (inerte) avec le menu et la déconnexion ; le bouton « Menu » le commande.
        self::assertCount(1, $crawler->filter('#tiroir.c-drawer[inert][aria-hidden="true"]'));
        self::assertCount(1, $crawler->filter('#tiroir a[href="/personnes"][aria-current="page"]'));
        self::assertCount(1, $crawler->filter('#tiroir a[href="/deconnexion"]'));
        self::assertCount(1, $crawler->filter('.c-header button[aria-controls="tiroir"][data-action="menu#ouvrir"]'));

        // Pied de page ALPS avec le menu.
        self::assertCount(1, $crawler->filter('footer.c-footer a[href="/postes"]'));
    }

    public function testSansConnexionNiTiroirNiPied(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $crawler = $client->request('GET', '/connexion');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.l-wrap__sabbath'));
        self::assertCount(0, $crawler->filter('#tiroir'));
        self::assertCount(0, $crawler->filter('footer.c-footer'));
    }
}
