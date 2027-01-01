<?php

namespace App\Tests\Controller;

use App\Tests\Support\Login;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ALPS 7-column layout: content, Sabbath column, navigation drawer, page banner and footer.
 */
final class LayoutTest extends WebTestCase
{
    use Login;

    public function testCoordinatorPagesFollowTheAlpsGrid(): void
    {
        $client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $crawler = $client->request('GET', '/fr/personnes/nouvelle');
        self::assertResponseIsSuccessful();

        // Six content columns, the seventh for the Sabbath, with the symbol that leads to the public page.
        self::assertCount(1, $crawler->filter('body.body > .l-wrap > .l-wrap__content > main#content'));
        self::assertCount(1, $crawler->filter('.l-wrap > .l-wrap__sabbath.l-sabbath a[href="/fr"] svg'));

        // ALPS page banner, then the breadcrumb up to the current page.
        self::assertCount(1, $crawler->filter('main .g-header.c-page-header__simple h1'));
        self::assertCount(1, $crawler->filter('main .c-breadcrumbs a[href="/fr/personnes"]'));
        self::assertCount(1, $crawler->filter('main .c-breadcrumbs [aria-current="page"]'));

        // Closed (inert) drawer with the menu and logout; the "Menu" button controls it.
        self::assertCount(1, $crawler->filter('#drawer.c-drawer[inert][aria-hidden="true"]'));
        self::assertCount(1, $crawler->filter('#drawer a[href="/fr/personnes"][aria-current="page"]'));
        self::assertCount(1, $crawler->filter('#drawer a[href="/fr/deconnexion"]'));
        self::assertCount(1, $crawler->filter('.c-header button[aria-controls="drawer"][data-action="menu#open"]'));

        // ALPS footer with the menu.
        self::assertCount(1, $crawler->filter('footer.c-footer a[href="/fr/postes"]'));
    }

    public function testWithoutLoginNoDrawerNorFooter(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $crawler = $client->request('GET', '/fr/connexion');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.l-wrap__sabbath'));
        self::assertCount(0, $crawler->filter('#drawer'));
        self::assertCount(0, $crawler->filter('footer.c-footer'));
    }
}
