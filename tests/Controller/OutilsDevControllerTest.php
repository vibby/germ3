<?php

namespace App\Tests\Controller;

use App\Entity\Affectation;
use App\Demo\DonneesDeDemo;
use App\Entity\CompteGoogle;
use App\Entity\Departement;
use App\Entity\Personne;
use App\Entity\Trimestre;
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
        $trimestre = new Trimestre('T1', 'sheet-de-test-0000000000');
        $em->persist($trimestre);
        $em->persist(new CompteGoogle('jeton'));
        $em->persist(new Personne('QUENTIN'));
        $em->flush();
        $c->get(Synchroniseur::class)->tirer($trimestre);
        self::assertGreaterThan(0, $em->getRepository(Affectation::class)->count([]));

        $crawler = $client->request('GET', '/parametres');
        $client->submit($crawler->selectButton('Réinitialiser les données de test')->form());
        self::assertResponseRedirects('/parametres');
        $client->followRedirect();

        self::assertSelectorTextContains('.g-flash', 'Données de test réinitialisées');
        $em->clear();
        // Les données d'avant ont disparu, celles de la démo les remplacent.
        self::assertNull($em->getRepository(Personne::class)->findOneBy(['nom' => 'QUENTIN']));
        self::assertCount(1, $em->getRepository(Trimestre::class)->findAll());
        self::assertFalse($em->getRepository(Trimestre::class)->findAll()[0]->estRelie());
        self::assertGreaterThan(20, $em->getRepository(Affectation::class)->count([]));
        self::assertSame(15, $em->getRepository(Personne::class)->count([]));
        self::assertSame(2, $em->getRepository(Departement::class)->count([]));
        // Hors dev, pas de mot de passe connu de tous.
        $admin = $em->getRepository(Personne::class)->findOneBy(['email' => DonneesDeDemo::SUPER_ADMIN]);
        self::assertTrue($admin->estAdmin());
        self::assertNull($admin->getMotDePasse());
        self::assertSame(1, $em->getRepository(CompteGoogle::class)->count([]));
        self::assertSame([], $sheets->ecritures);
        // Relancée, elle repart des mêmes données.
        $client->submit($client->request('GET', '/parametres')->selectButton('Réinitialiser les données de test')->form());
        $em->clear();
        self::assertSame(15, $em->getRepository(Personne::class)->count([]));
    }
}
