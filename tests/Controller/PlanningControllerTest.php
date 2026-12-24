<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PlanningControllerTest extends WebTestCase
{
    public function testAccueilDemandeUneConnexion(): void
    {
        $client = static::createClient();
        $client->request('GET', '/');

        self::assertResponseStatusCodeSame(401);
    }

    public function testAccueilAvecLeCompteAdmin(): void
    {
        $client = static::createClient([], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'germ']);
        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Planning');
    }

    public function testMauvaisMotDePasseRefuse(): void
    {
        $client = static::createClient([], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'faux']);
        $client->request('GET', '/');

        self::assertResponseStatusCodeSame(401);
    }
}
