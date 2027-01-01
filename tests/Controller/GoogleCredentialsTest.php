<?php

namespace App\Tests\Controller;

use App\Entity\GoogleAccount;
use App\Google\GoogleAuthorization;
use App\Settings\Settings;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class GoogleCredentialsTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;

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
        $crawler = $this->client->request('GET', '/fr/parametres');
        $this->client->submit($crawler->selectButton('Enregistrer les identifiants')->form([
            'client_id' => $id,
            'client_secret' => $secret,
        ]));
        $this->client->followRedirect();
    }

    public function testWithoutCredentialsTheFormIsOpenAndGivesTheCallbackAddress(): void
    {
        $crawler = $this->client->request('GET', '/fr/parametres');

        self::assertNotNull($crawler->filter('details')->attr('open'));
        self::assertSelectorTextContains('details', 'http://localhost/google/retour');
        self::assertSelectorNotExists('button:contains("Connecter le compte Google")');
    }

    public function testQuartersPageSendsToSettingsWithoutCredentials(): void
    {
        $this->client->request('GET', '/fr/trimestres');
        self::assertSelectorExists('main a[href="/fr/parametres"]');
        self::assertSelectorNotExists('input[name="client_id"]');
        self::assertSelectorNotExists('button:contains("Connecter le compte Google")');

        $this->save(self::ID, 'GOCSPX-secret-de-test');
        $crawler = $this->client->request('GET', '/fr/trimestres');
        self::assertSelectorNotExists('main a[href="/fr/parametres"]');
        self::assertSelectorExists('button:contains("Connecter le compte Google")');
        self::assertNotNull($crawler->filter('#choose-sheet')->attr('disabled'), 'Pas de sélecteur sans compte connecté.');
    }

    public function testPickerNeedsTheApiKeyAndTheAccount(): void
    {
        $this->client->request('GET', '/fr/google/selecteur');
        self::assertResponseStatusCodeSame(409);

        $crawler = $this->client->request('GET', '/fr/parametres');
        $this->client->submit($crawler->selectButton('Enregistrer les identifiants')->form([
            'client_id' => self::ID,
            'client_secret' => 'GOCSPX-secret-de-test',
            'api_key' => 'AIza-cle-de-test',
        ]));
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new GoogleAccount('jeton-de-renouvellement'));
        $em->flush();
        static::getContainer()->get('cache.app')->delete('google_jeton_acces');
        static::getContainer()->get('cache.app')->get('google_jeton_acces', fn () => 'jeton-d-acces-de-test');

        $crawler = $this->client->request('GET', '/fr/trimestres');
        self::assertNull($crawler->filter('#choose-sheet')->attr('disabled'));
        self::assertSelectorTextContains('[aria-labelledby="google-account"]', 'Connecté');

        $this->client->request('GET', '/fr/google/selecteur');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame(
            ['token' => 'jeton-d-acces-de-test', 'key' => 'AIza-cle-de-test', 'project' => '123456'],
            json_decode((string) $this->client->getResponse()->getContent(), true),
        );
    }

    public function testSavingCredentialsEncryptsTheSecret(): void
    {
        $this->save(self::ID, 'GOCSPX-secret-de-test');

        self::assertSelectorTextContains('.g-flash', 'Identifiants Google enregistrés.');
        self::assertSelectorExists('main a[href="/fr/trimestres"]');
        $settings = static::getContainer()->get(Settings::class);
        self::assertSame(self::ID, $settings->read(GoogleAuthorization::SETTING_ID));
        self::assertSame('GOCSPX-secret-de-test', $settings->read(GoogleAuthorization::SETTING_SECRET));
        self::assertStringNotContainsString('GOCSPX', Given::found($settings->raw(GoogleAuthorization::SETTING_SECRET)));
        // The secret is never shown again.
        self::assertStringNotContainsString('GOCSPX', (string) $this->client->getResponse()->getContent());
    }

    public function testEmptySecretKeepsTheOldOne(): void
    {
        $this->save(self::ID, 'GOCSPX-secret-de-test');
        $this->save(self::ID, '');

        self::assertSame('GOCSPX-secret-de-test', static::getContainer()->get(Settings::class)->read(GoogleAuthorization::SETTING_SECRET));
    }

    public function testChangingClientIdDisconnectsTheAccount(): void
    {
        $this->save(self::ID, 'GOCSPX-secret-de-test');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new GoogleAccount('jeton-de-renouvellement'));
        $em->flush();

        $this->save('autre-client.apps.googleusercontent.com', '');

        self::assertSelectorTextContains('.g-flash', 'reconnectez le compte Google');
        self::assertSame(0, $em->getRepository(GoogleAccount::class)->count([]));
    }

    public function testConnectingLetsChooseTheAccount(): void
    {
        $this->save(self::ID, 'GOCSPX-secret-de-test');
        $crawler = $this->client->request('GET', '/fr/trimestres');
        $this->client->submit($crawler->selectButton('Connecter le compte Google')->form());

        $address = Given::found($this->client->getResponse()->headers->get('Location'));
        self::assertStringStartsWith('https://accounts.google.com/', $address);
        parse_str((string) parse_url($address, \PHP_URL_QUERY), $parameters);
        self::assertSame('select_account consent', $parameters['prompt']);
        self::assertSame('offline', $parameters['access_type']);
        self::assertSame('https://www.googleapis.com/auth/drive.file', $parameters['scope']);

        // On return, even when refused, we come back to the Quarters page.
        $this->client->request('GET', '/google/retour?state='.Given::string($parameters['state']).'&error=access_denied');
        self::assertResponseRedirects('/fr/trimestres');
    }

    public function testInvalidClientIdRefused(): void
    {
        $this->save('pas-un-id', 'secret');

        self::assertSelectorTextContains('.g-flash', '.apps.googleusercontent.com');
        self::assertNull(static::getContainer()->get(Settings::class)->read(GoogleAuthorization::SETTING_ID));
    }
}
