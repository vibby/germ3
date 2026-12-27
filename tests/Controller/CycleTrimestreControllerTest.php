<?php

namespace App\Tests\Controller;

use App\Entity\Trimestre;
use App\Planning\Cycle\CycleTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CycleTrimestreControllerTest extends WebTestCase
{
    use BaseVide;
    use Connexion;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::connecter(static::createClient());
        $this->client->disableReboot();
        $this->viderLaBase(static::getContainer()->get(EntityManagerInterface::class));
        static::getContainer()->get(FauxSheets::class)->panne = null;
    }

    public function testCalendrierActivationEtLancementALaMain(): void
    {
        $periode = PeriodeTrimestre::prochainApres(static::getContainer()->get(CycleTrimestre::class)->aujourdhui());

        $crawler = $this->client->request('GET', '/trimestres');
        self::assertSelectorTextContains('#cycle', 'Préparation de '.mb_strtolower($periode->libelle()));
        self::assertCount(3, $crawler->filter('tr[data-etape]'));
        self::assertSame('bientot', $crawler->filter('tr[data-etape="disponibilites"]')->attr('data-etat'));
        self::assertSelectorTextContains('#cycle + p', 'Automatisme suspendu');

        $this->client->submit($crawler->selectButton('Activer l’automatisme')->form());
        self::assertResponseRedirects('/trimestres#cycle');
        self::assertTrue(static::getContainer()->get(CycleTrimestre::class)->estActif());

        $crawler = $this->client->request('GET', '/trimestres');
        self::assertSelectorTextContains('#cycle + p', 'Automatisme activé');
        $this->client->submit($crawler->filter('tr[data-etape="sheet"]')->selectButton('Lancer')->form());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash', $periode->libelle());
        self::assertSame('faite', $crawler->filter('tr[data-etape="sheet"]')->attr('data-etat'));
        self::assertSame(1, static::getContainer()->get(EntityManagerInterface::class)->getRepository(Trimestre::class)->count([]));
        self::assertCount(0, $crawler->filter('tr[data-etape="sheet"] button'));
    }

    public function testUneEtapePasEncoreProgrammeeNAPasDeBouton(): void
    {
        $crawler = $this->client->request('GET', '/trimestres');
        self::assertCount(0, $crawler->filter('tr[data-etape="disponibilites"] button'));

        $periode = PeriodeTrimestre::prochainApres(new \DateTimeImmutable())->code();
        $this->client->request('POST', '/trimestres/cycle/'.$periode.'/disponibilites', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);
    }
}
