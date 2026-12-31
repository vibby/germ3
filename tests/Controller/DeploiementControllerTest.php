<?php

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class DeploiementControllerTest extends WebTestCase
{
    public function testMauvaisJetonRepond404(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $client->request('POST', '/_deploiement/migrations', server: ['HTTP_X_DEPLOIEMENT_JETON' => 'faux']);

        self::assertResponseStatusCodeSame(404);
    }

    public function testLesMigrationsCreentLeSchemaSurUneBaseVide(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $connexion = static::getContainer()->get(Connection::class);
        $connexion->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($connexion->createSchemaManager()->listTableNames() as $table) {
            $connexion->executeStatement('DROP TABLE `'.$table.'`');
        }
        $connexion->executeStatement('SET FOREIGN_KEY_CHECKS = 1');

        $client->request('POST', '/_deploiement/migrations', server: ['HTTP_X_DEPLOIEMENT_JETON' => 'jeton-de-test-0123456789abcdef0123456789']);

        self::assertResponseIsSuccessful();
        self::assertContains('affectation', $connexion->createSchemaManager()->listTableNames());
    }
}
