<?php

namespace App\Tests\Controller;

use App\Demo\DemoData;
use App\Entity\Assignment;
use App\Entity\Department;
use App\Entity\GoogleAccount;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Planning\Sync\Synchronizer;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeSheets;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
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
        $quarter = new Quarter('T1', 'sheet-de-test-0000000000');
        $em->persist($quarter);
        $em->persist(new GoogleAccount('jeton'));
        $em->persist(new Person('QUENTIN'));
        $em->flush();
        $c->get(Synchronizer::class)->pull($quarter);
        self::assertGreaterThan(0, $em->getRepository(Assignment::class)->count([]));

        $crawler = $client->request('GET', '/fr/parametres');
        $client->submit($crawler->selectButton('Réinitialiser les données de test')->form());
        self::assertResponseRedirects('/fr/parametres');
        $client->followRedirect();

        self::assertSelectorTextContains('.g-flash', 'Données de test réinitialisées');
        $em->clear();
        // The earlier data are gone, the demo's replace them.
        self::assertNull($em->getRepository(Person::class)->findOneBy(['name' => 'QUENTIN']));
        self::assertCount(1, $em->getRepository(Quarter::class)->findAll());
        self::assertFalse($em->getRepository(Quarter::class)->findAll()[0]->isLinked());
        self::assertGreaterThan(20, $em->getRepository(Assignment::class)->count([]));
        self::assertSame(15, $em->getRepository(Person::class)->count([]));
        self::assertSame(2, $em->getRepository(Department::class)->count([]));
        // Outside dev, no password known to everyone.
        $admin = Given::found($em->getRepository(Person::class)->findOneBy(['email' => DemoData::SUPER_ADMIN]));
        self::assertTrue($admin->isAdmin());
        self::assertNull($admin->getPassword());
        self::assertSame(1, $em->getRepository(GoogleAccount::class)->count([]));
        self::assertSame([], $sheets->writes);
        // Run again, it starts from the same data.
        $client->submit($client->request('GET', '/fr/parametres')->selectButton('Réinitialiser les données de test')->form());
        $em->clear();
        self::assertSame(15, $em->getRepository(Person::class)->count([]));
    }
}
