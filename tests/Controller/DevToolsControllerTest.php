<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Demo\DemoData;
use App\Entity\GoogleAccount;
use App\Entity\Department;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Planning\Sync\Synchronizer;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Login;
use App\Tests\Support\FakeSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class DevToolsControllerTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;

    public function testResetReplacesWithTheTestData(): void
    {
        $client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $client->disableReboot();
        $c = static::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($em);
        $sheets = $c->get(FakeSheets::class);
        $sheets->files['sheet-de-test-0000000000'] = FakeSheets::schedule();
        $quarter = new \App\Entity\Quarter('T1', 'sheet-de-test-0000000000');
        $em->persist($quarter);
        $em->persist(new \App\Entity\GoogleAccount('jeton'));
        $em->persist(new \App\Entity\Person('QUENTIN'));
        $em->flush();
        $c->get(Synchronizer::class)->pull($quarter);
        self::assertGreaterThan(0, $em->getRepository(\App\Entity\Assignment::class)->count([]));

        $crawler = $client->request('GET', '/parametres');
        $client->submit($crawler->selectButton('Réinitialiser les données de test')->form());
        self::assertResponseRedirects('/parametres');
        $client->followRedirect();

        self::assertSelectorTextContains('.g-flash', 'Données de test réinitialisées');
        $em->clear();
        // The earlier data are gone, the demo's replace them.
        self::assertNull($em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'QUENTIN']));
        self::assertCount(1, $em->getRepository(\App\Entity\Quarter::class)->findAll());
        self::assertFalse($em->getRepository(\App\Entity\Quarter::class)->findAll()[0]->isLinked());
        self::assertGreaterThan(20, $em->getRepository(\App\Entity\Assignment::class)->count([]));
        self::assertSame(15, $em->getRepository(\App\Entity\Person::class)->count([]));
        self::assertSame(2, $em->getRepository(\App\Entity\Department::class)->count([]));
        // Outside dev, no password known to everyone.
        $admin = $em->getRepository(\App\Entity\Person::class)->findOneBy(['email' => DemoData::SUPER_ADMIN]);
        self::assertTrue($admin->isAdmin());
        self::assertNull($admin->getPassword());
        self::assertSame(1, $em->getRepository(\App\Entity\GoogleAccount::class)->count([]));
        self::assertSame([], $sheets->writes);
        // Run again, it starts from the same data.
        $client->submit($client->request('GET', '/parametres')->selectButton('Réinitialiser les données de test')->form());
        $em->clear();
        self::assertSame(15, $em->getRepository(\App\Entity\Person::class)->count([]));
    }
}
