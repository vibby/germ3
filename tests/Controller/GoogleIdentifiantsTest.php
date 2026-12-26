<?php

namespace App\Tests\Controller;

use App\Entity\CompteGoogle;
use App\Google\AutorisationGoogle;
use App\Reglages\Reglages;
use App\Tests\Support\BaseVide;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class GoogleIdentifiantsTest extends WebTestCase
{
    use BaseVide;

    private const ID = '123456-abcdef.apps.googleusercontent.com';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'germ']);
        $this->client->disableReboot();
        $this->viderLaBase(static::getContainer()->get(EntityManagerInterface::class));
    }

    private function enregistrer(string $id, string $secret): void
    {
        $crawler = $this->client->request('GET', '/parametres');
        $this->client->submit($crawler->selectButton('Enregistrer les identifiants')->form([
            'client_id' => $id,
            'client_secret' => $secret,
        ]));
        $this->client->followRedirect();
    }

    public function testSansIdentifiantsLeFormulaireEstOuvertEtDonneLAdresseDeRetour(): void
    {
        $crawler = $this->client->request('GET', '/parametres');

        self::assertNotNull($crawler->filter('details')->attr('open'));
        self::assertSelectorTextContains('details', 'http://localhost/google/retour');
        self::assertSelectorNotExists('button:contains("Connecter le compte Google")');
    }

    public function testLaPageTrimestresRenvoieVersLesParametresSansCompteConnecte(): void
    {
        $this->client->request('GET', '/trimestres');
        self::assertSelectorExists('main a[href="/parametres"]');
        self::assertSelectorNotExists('input[name="client_id"]');

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new CompteGoogle('jeton-de-renouvellement'));
        $em->flush();

        $this->client->request('GET', '/trimestres');
        self::assertSelectorNotExists('main a[href="/parametres"]');
    }

    public function testEnregistrerLesIdentifiantsChiffreLeSecret(): void
    {
        $this->enregistrer(self::ID, 'GOCSPX-secret-de-test');

        self::assertSelectorTextContains('.g-flash', 'Identifiants Google enregistrés.');
        self::assertSelectorExists('button:contains("Connecter le compte Google")');
        $reglages = static::getContainer()->get(Reglages::class);
        self::assertSame(self::ID, $reglages->lire(AutorisationGoogle::REGLAGE_ID));
        self::assertSame('GOCSPX-secret-de-test', $reglages->lire(AutorisationGoogle::REGLAGE_SECRET));
        self::assertStringNotContainsString('GOCSPX', $reglages->brut(AutorisationGoogle::REGLAGE_SECRET));
        // Le secret n'est jamais réaffiché.
        self::assertStringNotContainsString('GOCSPX', $this->client->getResponse()->getContent());
    }

    public function testSecretVideGardeLAncien(): void
    {
        $this->enregistrer(self::ID, 'GOCSPX-secret-de-test');
        $this->enregistrer(self::ID, '');

        self::assertSame('GOCSPX-secret-de-test', static::getContainer()->get(Reglages::class)->lire(AutorisationGoogle::REGLAGE_SECRET));
    }

    public function testChangerDIdClientDeconnecteLeCompte(): void
    {
        $this->enregistrer(self::ID, 'GOCSPX-secret-de-test');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new CompteGoogle('jeton-de-renouvellement'));
        $em->flush();

        $this->enregistrer('autre-client.apps.googleusercontent.com', '');

        self::assertSelectorTextContains('.g-flash', 'reconnectez le compte Google');
        self::assertSame(0, $em->getRepository(CompteGoogle::class)->count([]));
    }

    public function testLaConnexionLaisseChoisirLeCompte(): void
    {
        $this->enregistrer(self::ID, 'GOCSPX-secret-de-test');
        $crawler = $this->client->request('GET', '/parametres');
        $this->client->submit($crawler->selectButton('Connecter le compte Google')->form());

        $adresse = $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://accounts.google.com/', $adresse);
        parse_str((string) parse_url($adresse, \PHP_URL_QUERY), $parametres);
        self::assertSame('select_account consent', $parametres['prompt']);
        self::assertSame('offline', $parametres['access_type']);
    }

    public function testIdClientInvalideRefuse(): void
    {
        $this->enregistrer('pas-un-id', 'secret');

        self::assertSelectorTextContains('.g-flash', '.apps.googleusercontent.com');
        self::assertNull(static::getContainer()->get(Reglages::class)->lire(AutorisationGoogle::REGLAGE_ID));
    }
}
