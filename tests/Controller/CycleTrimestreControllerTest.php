<?php

namespace App\Tests\Controller;

use App\Entity\Quarter;
use App\Planning\Cycle\QuarterCycle;
use App\Planning\Quarter\QuarterPeriod;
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
        $this->client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->viderLaBase(static::getContainer()->get(EntityManagerInterface::class));
        static::getContainer()->get(FauxSheets::class)->panne = null;
    }

    public function testCalendrierActivationEtLancementALaMain(): void
    {
        $periode = QuarterPeriod::nextAfter(static::getContainer()->get(QuarterCycle::class)->today());

        $crawler = $this->client->request('GET', '/trimestres');
        self::assertSelectorTextContains('#cycle', 'Préparation de '.mb_strtolower($periode->label()));
        self::assertCount(4, $crawler->filter('tr[data-etape]'));
        self::assertNotSame('bientot', $crawler->filter('tr[data-etape="disponibilites"]')->attr('data-etat'), 'Toutes les étapes sont programmées.');
        self::assertSelectorTextContains('[aria-labelledby="cycle"] .g-section__intro', 'Automatisme suspendu');

        $this->client->submit($crawler->selectButton('Activer l’automatisme')->form());
        self::assertResponseRedirects('/trimestres#cycle');
        self::assertTrue(static::getContainer()->get(QuarterCycle::class)->isActive());

        $crawler = $this->client->request('GET', '/trimestres');
        self::assertSelectorTextContains('[aria-labelledby="cycle"] .g-section__intro', 'Automatisme activé');
        $this->client->submit($crawler->filter('tr[data-etape="sheet"]')->selectButton('Lancer')->form());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash', $periode->label());
        self::assertSame('faite', $crawler->filter('tr[data-etape="sheet"]')->attr('data-etat'));
        self::assertSame(1, static::getContainer()->get(EntityManagerInterface::class)->getRepository(\App\Entity\Quarter::class)->count([]));
        self::assertCount(0, $crawler->filter('tr[data-etape="sheet"] button'));
    }

    public function testLancerDemandeLeJetonDuFormulaire(): void
    {
        $periode = QuarterPeriod::nextAfter(new \DateTimeImmutable())->code();
        $this->client->request('POST', '/trimestres/cycle/'.$periode.'/disponibilites', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);
    }
}
