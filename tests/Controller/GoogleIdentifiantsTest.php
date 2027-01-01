<?php

namespace App\Tests\Controller;

use App\Entity\GoogleAccount;
use App\Google\GoogleAuthorization;
use App\Settings\Settings;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class GoogleIdentifiantsTest extends WebTestCase
{
    use BaseVide;
    use Connexion;

    private const ID = '123456-abcdef.apps.googleusercontent.com';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->emptyDatabase(static::getContainer()->get(EntityManagerInterface::class));
    }

    private function save(string $id, string $secret): void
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

    public function testLaPageTrimestresRenvoieVersLesParametresSansIdentifiants(): void
    {
        $this->client->request('GET', '/trimestres');
        self::assertSelectorExists('main a[href="/parametres"]');
        self::assertSelectorNotExists('input[name="client_id"]');
        self::assertSelectorNotExists('button:contains("Connecter le compte Google")');

        $this->save(self::ID, 'GOCSPX-secret-de-test');
        $crawler = $this->client->request('GET', '/trimestres');
        self::assertSelectorNotExists('main a[href="/parametres"]');
        self::assertSelectorExists('button:contains("Connecter le compte Google")');
        self::assertNotNull($crawler->filter('#choisir-sheet')->attr('disabled'), 'Pas de sélecteur sans compte connecté.');
    }

    public function testLeSelecteurDemandeLaCleApiEtLeCompte(): void
    {
        $this->client->request('GET', '/google/selecteur');
        self::assertResponseStatusCodeSame(409);

        $crawler = $this->client->request('GET', '/parametres');
        $this->client->submit($crawler->selectButton('Enregistrer les identifiants')->form([
            'client_id' => self::ID,
            'client_secret' => 'GOCSPX-secret-de-test',
            'api_key' => 'AIza-cle-de-test',
        ]));
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new \App\Entity\GoogleAccount('jeton-de-renouvellement'));
        $em->flush();
        static::getContainer()->get('cache.app')->delete('google_jeton_acces');
        static::getContainer()->get('cache.app')->get('google_jeton_acces', fn () => 'jeton-d-acces-de-test');

        $crawler = $this->client->request('GET', '/trimestres');
        self::assertNull($crawler->filter('#choisir-sheet')->attr('disabled'));
        self::assertSelectorTextContains('[aria-labelledby="compte-google"]', 'Connecté');

        $this->client->request('GET', '/google/selecteur');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame(
            ['token' => 'jeton-d-acces-de-test', 'key' => 'AIza-cle-de-test', 'project' => '123456'],
            json_decode($this->client->getResponse()->getContent(), true),
        );
    }

    public function testEnregistrerLesIdentifiantsChiffreLeSecret(): void
    {
        $this->save(self::ID, 'GOCSPX-secret-de-test');

        self::assertSelectorTextContains('.g-flash', 'Identifiants Google enregistrés.');
        self::assertSelectorExists('main a[href="/trimestres"]');
        $settings = static::getContainer()->get(Settings::class);
        self::assertSame(self::ID, $settings->read(GoogleAuthorization::SETTING_ID));
        self::assertSame('GOCSPX-secret-de-test', $settings->read(GoogleAuthorization::SETTING_SECRET));
        self::assertStringNotContainsString('GOCSPX', $settings->raw(GoogleAuthorization::SETTING_SECRET));
        // Le secret n'est jamais réaffiché.
        self::assertStringNotContainsString('GOCSPX', $this->client->getResponse()->getContent());
    }

    public function testSecretVideGardeLAncien(): void
    {
        $this->save(self::ID, 'GOCSPX-secret-de-test');
        $this->save(self::ID, '');

        self::assertSame('GOCSPX-secret-de-test', static::getContainer()->get(Settings::class)->read(GoogleAuthorization::SETTING_SECRET));
    }

    public function testChangerDIdClientDeconnecteLeCompte(): void
    {
        $this->save(self::ID, 'GOCSPX-secret-de-test');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new \App\Entity\GoogleAccount('jeton-de-renouvellement'));
        $em->flush();

        $this->save('autre-client.apps.googleusercontent.com', '');

        self::assertSelectorTextContains('.g-flash', 'reconnectez le compte Google');
        self::assertSame(0, $em->getRepository(\App\Entity\GoogleAccount::class)->count([]));
    }

    public function testLaConnexionLaisseChoisirLeCompte(): void
    {
        $this->save(self::ID, 'GOCSPX-secret-de-test');
        $crawler = $this->client->request('GET', '/trimestres');
        $this->client->submit($crawler->selectButton('Connecter le compte Google')->form());

        $address = $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://accounts.google.com/', $address);
        parse_str((string) parse_url($address, \PHP_URL_QUERY), $parameters);
        self::assertSame('select_account consent', $parameters['prompt']);
        self::assertSame('offline', $parameters['access_type']);
        self::assertSame('https://www.googleapis.com/auth/drive.file', $parameters['scope']);

        // Au retour, même refusé, on revient sur la page Trimestres.
        $this->client->request('GET', '/google/retour?state='.$parameters['state'].'&error=access_denied');
        self::assertResponseRedirects('/trimestres');
    }

    public function testIdClientInvalideRefuse(): void
    {
        $this->save('pas-un-id', 'secret');

        self::assertSelectorTextContains('.g-flash', '.apps.googleusercontent.com');
        self::assertNull(static::getContainer()->get(Settings::class)->read(GoogleAuthorization::SETTING_ID));
    }
}
