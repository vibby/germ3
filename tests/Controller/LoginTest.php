<?php

namespace App\Tests\Controller;

use App\Entity\Person;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class LoginTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;

    private const MOT_DE_PASSE = 'un mot de passe solide';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        static::getContainer()->get('cache.rate_limiter')->clear();
        foreach (['IRIS', 'MARC'] as $name) {
            $person = new Person($name);
            $person->identify(mb_convert_case($name, \MB_CASE_TITLE), 'Test');
            $this->em->persist($person);
        }
        $this->em->flush();
    }

    private function logIn(string $identifier, string $password): void
    {
        $crawler = $this->client->request('GET', '/fr/connexion');
        $this->client->submit($crawler->selectButton('Se connecter')->form(['username' => $identifier, 'password' => $password]));
    }

    /**
     * An admin opens Iris's record and saves it.
     *
     * @param array<mixed> $fields
     */
    private function record(array $fields): void
    {
        $iris = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        $crawler = $this->client->request('GET', '/fr/personnes/'.$iris->getId());
        $form = $crawler->selectButton('Enregistrer')->form();
        $this->client->submit($form, $fields);
    }

    /** Iris has an account, as after following her invitation. */
    private function irisAdmin(): void
    {
        $iris = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        $iris->setAdmin(true);
        $iris->setEmail('iris@example.org');
        $iris->setPassword(static::getContainer()->get('security.password_hasher_factory')->getPasswordHasher(\App\Security\AdminUser::class)->hash(self::MOT_DE_PASSE));
        $this->em->flush();
    }

    public function testAPersonOfTheAdminGroupLogsIn(): void
    {
        self::connect($this->client);
        // The record does not bring into the admin group, and gives no password: that is the invitation.
        $iris = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        $crawler = $this->client->request('GET', '/fr/personnes/'.$iris->getId());
        self::assertCount(0, $crawler->filter('input[name="password"], input[name="admin"]'));
        self::assertSelectorTextContains('section[aria-labelledby="access"]', 'Inviter comme responsable');
        $this->client->request('POST', '/fr/personnes/'.$iris->getId(), ['_token' => $crawler->filter('input[name="_token"]')->attr('value'), 'first_name' => 'Iris', 'last_name' => 'Test', 'admin' => '1', 'email' => 'iris@example.org', 'password' => self::MOT_DE_PASSE]);
        $this->em->clear();
        $iris = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        self::assertFalse($iris->isAdmin(), 'Une saisie forgée ne fait pas entrer au groupe.');
        self::assertNull($iris->getPassword());

        $this->irisAdmin();
        $this->client->request('GET', '/fr/personnes');
        self::assertSelectorTextContains('tbody', 'admin');
        $iris = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        self::assertNotSame(self::MOT_DE_PASSE, $iris->getPassword(), 'Seule l’empreinte est gardée.');
        // Her record no longer offers the invitation, but allows demoting her.
        $crawler = $this->client->request('GET', '/fr/personnes/'.$iris->getId());
        self::assertCount(0, $crawler->filter('input[name="admin"]'));
        self::assertSelectorExists('section[aria-labelledby="access"] button[form="demote"]');
        self::assertSelectorTextNotContains('main', 'Inviter comme responsable');
        // Saving the record does not take her out of the group.
        $this->record([]);
        self::assertResponseRedirects('/fr/personnes');
        $this->em->clear();
        self::assertTrue(Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']))->isAdmin());

        $this->client->request('GET', '/fr/deconnexion');
        $this->client->request('GET', '/fr/planning');
        self::assertResponseRedirects('/fr/connexion');

        $this->logIn('iris@example.org', 'pas le bon');
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(401);
        self::assertSelectorTextContains('[role=alert]', 'E-mail ou mot de passe incorrect');
        self::assertInputValueSame('username', 'iris@example.org');

        $this->logIn('IRIS@example.org', self::MOT_DE_PASSE);
        self::assertResponseRedirects('/fr/planning');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('header', 'Iris');
        self::assertSelectorExists('header a[href="/fr/deconnexion"]');
    }

    public function testLeavingTheAdminGroupLogsOut(): void
    {
        $this->irisAdmin();
        $this->logIn('iris@example.org', self::MOT_DE_PASSE);
        $this->client->request('GET', '/fr/personnes');
        self::assertResponseIsSuccessful();

        // Iris cannot demote herself (safeguard): her record does not offer it.
        $iris = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        $this->client->request('GET', '/fr/personnes/'.$iris->getId());
        self::assertSelectorNotExists('form#demote');
        // Another super admin demotes her: her own session is no longer worth anything.
        $iris = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        $iris->setAdmin(false);
        $iris->setDepartment(null);
        $this->em->flush();
        $this->em->clear();
        $this->client->request('GET', '/fr/personnes');
        self::assertResponseRedirects('/fr/connexion');
        $iris = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        self::assertNull($iris->getPassword(), 'Le mot de passe est effacé.');
        self::assertSame('iris@example.org', $iris->getEmail());
    }

    public function testChangingThePasswordLogsOutOtherSessions(): void
    {
        $this->irisAdmin();
        $this->logIn('iris@example.org', self::MOT_DE_PASSE);

        $iris = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        $iris->setPassword(password_hash('autre mot de passe', \PASSWORD_BCRYPT, ['cost' => 4]));
        $this->em->flush();
        $this->client->request('GET', '/fr/personnes');
        self::assertResponseRedirects('/fr/connexion');
    }

    public function testAPersonOutsideTheGroupCannotLogIn(): void
    {
        $marc = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'MARC']));
        $marc->setEmail('marc@example.org');
        $marc->setPassword(password_hash(self::MOT_DE_PASSE, \PASSWORD_BCRYPT, ['cost' => 4]));
        $this->em->flush();

        $this->logIn('marc@example.org', self::MOT_DE_PASSE);
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(401);
    }

    public function testTwoPeopleDoNotShareAnEmail(): void
    {
        $marc = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'MARC']));
        $marc->setEmail('marc@example.org');
        $this->em->flush();
        self::connect($this->client);
        $this->record(['email' => 'MARC@example.org']);
        self::assertSelectorTextContains('[role=alert]', 'déjà celle de Marc');
    }

    public function testTheFallbackAccountAndLimitedAttempts(): void
    {
        $this->logIn('admin', 'germ');
        self::assertResponseRedirects('/fr/planning');
        $this->client->restart();

        for ($i = 0; $i < 5; ++$i) {
            $this->logIn('admin', 'faux');
        }
        $this->logIn('admin', 'germ');
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role=alert]', 'Trop d’essais');
    }
}
