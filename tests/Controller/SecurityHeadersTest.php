<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SecurityHeadersTest extends WebTestCase
{
    public function testEveryPageHasTheSecurityHeaders(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $client->request('GET', '/fr/connexion');
        $headers = $client->getResponse()->headers;
        self::assertSame('DENY', $headers->get('X-Frame-Options'));
        self::assertSame("frame-ancestors 'none'", $headers->get('Content-Security-Policy'));
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        self::assertSame('strict-origin-when-cross-origin', $headers->get('Referrer-Policy'));
        self::assertNull($headers->get('Strict-Transport-Security'), 'seulement en HTTPS');

        $client->request('GET', 'https://localhost/fr/connexion');
        self::assertSame('max-age=31536000', $client->getResponse()->headers->get('Strict-Transport-Security'));
    }

    public function testAPageWithATokenKeepsItsPolicy(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $client->request('GET', '/fr/disponibilites/inconnu');
        self::assertSame('no-referrer', $client->getResponse()->headers->get('Referrer-Policy'));
        self::assertSame('DENY', $client->getResponse()->headers->get('X-Frame-Options'));
    }
}
