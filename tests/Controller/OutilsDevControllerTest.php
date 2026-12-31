<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Demo\DonneesDeDemo;
use App\Entity\GoogleAccount;
use App\Entity\Department;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Planning\Synchronisation\Synchroniseur;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class OutilsDevControllerTest extends WebTestCase
{
    use BaseVide;
    use Connexion;

    public function testReinitialiserRemplaceParLesDonneesDeTest(): void
    {
        $client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $client->disableReboot();
        $c = static::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($em);
        $sheets = $c->get(FauxSheets::class);
        $sheets->fichiers['sheet-de-test-0000000000'] = FauxSheets::planning();
        $trimestre = new \App\Entity\Quarter('T1', 'sheet-de-test-0000000000');
        $em->persist($trimestre);
        $em->persist(new \App\Entity\GoogleAccount('jeton'));
        $em->persist(new \App\Entity\Person('QUENTIN'));
        $em->flush();
        $c->get(Synchroniseur::class)->tirer($trimestre);
        self::assertGreaterThan(0, $em->getRepository(\App\Entity\Assignment::class)->count([]));

        $crawler = $client->request('GET', '/parametres');
        $client->submit($crawler->selectButton('Réinitialiser les données de test')->form());
        self::assertResponseRedirects('/parametres');
        $client->followRedirect();

        self::assertSelectorTextContains('.g-flash', 'Données de test réinitialisées');
        $em->clear();
        // Les données d'avant ont disparu, celles de la démo les remplacent.
        self::assertNull($em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'QUENTIN']));
        self::assertCount(1, $em->getRepository(\App\Entity\Quarter::class)->findAll());
        self::assertFalse($em->getRepository(\App\Entity\Quarter::class)->findAll()[0]->isLinked());
        self::assertGreaterThan(20, $em->getRepository(\App\Entity\Assignment::class)->count([]));
        self::assertSame(15, $em->getRepository(\App\Entity\Person::class)->count([]));
        self::assertSame(2, $em->getRepository(\App\Entity\Department::class)->count([]));
        // Hors dev, pas de mot de passe connu de tous.
        $admin = $em->getRepository(\App\Entity\Person::class)->findOneBy(['email' => DonneesDeDemo::SUPER_ADMIN]);
        self::assertTrue($admin->isAdmin());
        self::assertNull($admin->getPassword());
        self::assertSame(1, $em->getRepository(\App\Entity\GoogleAccount::class)->count([]));
        self::assertSame([], $sheets->ecritures);
        // Relancée, elle repart des mêmes données.
        $client->submit($client->request('GET', '/parametres')->selectButton('Réinitialiser les données de test')->form());
        $em->clear();
        self::assertSame(15, $em->getRepository(\App\Entity\Person::class)->count([]));
    }
}
