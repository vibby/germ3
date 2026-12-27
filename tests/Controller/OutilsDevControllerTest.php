<?php

namespace App\Tests\Controller;

use App\Entity\Affectation;
use App\Entity\CompteGoogle;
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

    public function testViderLaBaseGardeLeCompteGoogleEtNeTouchepasAuSheet(): void
    {
        $client = self::connecter(static::createClient());
        $client->disableReboot();
        $c = static::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($em);
        $sheets = $c->get(FauxSheets::class);
        $sheets->fichiers['sheet-de-test-0000000000'] = FauxSheets::planning();
        $trimestre = new Trimestre('T1', 'sheet-de-test-0000000000');
        $em->persist($trimestre);
        $em->persist(new CompteGoogle('jeton'));
        $em->flush();
        $c->get(Synchroniseur::class)->tirer($trimestre);
        self::assertGreaterThan(0, $em->getRepository(Affectation::class)->count([]));

        $crawler = $client->request('GET', '/parametres');
        $client->submit($crawler->selectButton('Vider la base')->form());
        $client->followRedirect();

        self::assertSelectorTextContains('.g-flash', 'Base vidée');
        $em->clear();
        foreach ([Affectation::class, Trimestre::class, Personne::class] as $classe) {
            self::assertSame(0, $em->getRepository($classe)->count([]), $classe);
        }
        self::assertSame(1, $em->getRepository(CompteGoogle::class)->count([]));
        self::assertSame([], $sheets->ecritures);
    }
}
