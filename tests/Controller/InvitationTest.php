<?php

namespace App\Tests\Controller;

use App\Entity\Invitation;
use App\Entity\Person;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;

final class InvitationTest extends WebTestCase
{
    use EmptyDatabase;
    use ClockSensitiveTrait;
    use Login;

    private const MOT_DE_PASSE = 'mon mot de passe tout neuf';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        self::mockTime('2027-01-10 12:00');
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);

        $iris = new Person('IRIS');
        $iris->setAdmin(true);
        $iris->setEmail('iris@example.org');
        $iris->setPassword(password_hash('mot de passe d’iris', \PASSWORD_BCRYPT, ['cost' => 4]));
        $this->em->persist($iris);
        $this->em->persist(new Person('MARC'));
        $this->em->flush();
    }

    /** @return ?string path of the link received by e-mail */
    private function invite(string $email, ?string $record = null, ?\App\Entity\Department $department = null): ?string
    {
        self::connect($this->client);
        $crawler = $this->client->request('GET', '/fr/personnes/responsables');
        $form = $crawler->selectButton('Envoyer l’invitation')->form(['email' => $email]);
        if (null !== $department) {
            Given::choice($form, 'department')->select((string) $department->getId());
        }
        if (null !== $record) {
            Given::choice($form, 'person')->select((string) Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => $record]))->getId());
        }
        $this->client->submit($form);
        self::assertResponseRedirects('/fr/personnes/responsables#invite');
        $message = self::getMailerMessage();
        $this->email = $message instanceof Email ? $message : null;
        $link = null === $this->email ? null : $this->receivedLink();
        $this->client->followRedirect();

        return $link;
    }

    public function testTheInvitationGoesOutInTheRecordsLanguage(): void
    {
        $marc = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'MARC']));
        $marc->setLanguage('es');
        $this->em->flush();

        // The coordinator reads the interface in English: the e-mail still goes out in Spanish.
        $this->client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('langue', 'en'));
        self::connect($this->client);
        $this->client->request('GET', '/fr/personnes/responsables');
        self::assertResponseRedirects('/en/people/coordinators');
        $crawler = $this->client->followRedirect();
        $form = $crawler->selectButton('Send the invitation')->form(['email' => 'marc@example.org']);
        Given::choice($form, 'person')->select((string) $marc->getId());
        $this->client->submit($form);
        $email = Given::email(self::getMailerMessage());
        self::assertSame('germ: cree su cuenta', $email->getSubject());
        self::assertStringContainsString('<html lang="es">', (string) $email->getHtmlBody());

        // An address without a record: in French.
        $crawler = $this->client->request('GET', '/en/people/coordinators');
        $this->client->submit($crawler->selectButton('Send the invitation')->form(['email' => 'nouveau@example.org']));
        self::assertSame('germ : créer votre compte', Given::email(self::getMailerMessage())->getSubject());
    }

    private ?Email $email = null;

    private function receivedLink(): string
    {
        $email = Given::email(self::getMailerMessage());
        self::assertEmailCount(1);

        return Given::match('#http://localhost(/fr/invitation/[A-Za-z0-9_-]+)#', Given::string($email->getTextBody()), 1);
    }

    /**
     * @param array<mixed> $fields
     */
    private function create(string $link, array $fields): void
    {
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Créer mon compte')->form($fields + ['password' => self::MOT_DE_PASSE, 'confirmation' => self::MOT_DE_PASSE]));
    }

    private function logIn(string $email): void
    {
        $crawler = $this->client->request('GET', '/fr/connexion');
        $this->client->submit($crawler->selectButton('Se connecter')->form(['username' => $email, 'password' => self::MOT_DE_PASSE]));
    }

    public function testInviteFromTheRecord(): void
    {
        self::connect($this->client);
        $sound = new \App\Entity\Department('Son');
        $this->em->persist($sound);
        $marc = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'MARC']));
        $marc->setEmail('marc@example.org');
        $this->em->flush();
        $crawler = $this->client->request('GET', '/fr/personnes/'.$marc->getId());
        $form = $crawler->selectButton('Envoyer l’invitation')->form();
        self::assertSame('marc@example.org', Given::field($form, 'email')->getValue(), 'Son adresse est proposée.');
        Given::choice($form, 'department')->select((string) $sound->getId());
        $this->client->submit($form);
        self::assertResponseRedirects('/fr/personnes/'.$marc->getId().'#access');
        $link = $this->receivedLink();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'Invitation envoyée à marc@example.org');
        self::assertSelectorTextContains('[data-invitation]', 'département Son');
        self::assertCount(1, $crawler->selectButton('Renvoyer l’invitation'));

        // Cancelled from the record, then sent again: only the last link works.
        $this->client->submit($crawler->selectButton('Annuler l’invitation')->form());
        self::assertResponseRedirects('/fr/personnes/'.$marc->getId().'#access');
        $crawler = $this->client->followRedirect();
        self::assertSelectorNotExists('[data-invitation]');
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link);
        self::assertResponseStatusCodeSame(404);

        self::connect($this->client);
        $crawler = $this->client->request('GET', '/fr/personnes/'.$marc->getId());
        $this->client->submit($crawler->selectButton('Envoyer l’invitation')->form());
        $link = $this->receivedLink();
        // His record came from the schedule: he completes his surname, the first name is suggested.
        $this->create($link, []);
        self::assertResponseStatusCodeSame(422);
        self::assertInputValueSame('first_name', 'Marc');
        $this->create($link, ['last_name' => 'Perrin']);
        self::assertResponseRedirects('/fr/connexion?username=marc@example.org');
        $this->em->clear();
        $marc = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'MARC']));
        self::assertTrue($marc->canLogIn());
        self::assertTrue($marc->isSuperAdmin(), 'Aucun département choisi cette fois.');
        self::assertSame('Marc Perrin', $marc->getFullName());
    }

    public function testACoordinatorInvitesIntoADepartment(): void
    {
        $sound = new \App\Entity\Department('Son');
        $this->em->persist($sound);
        $this->em->flush();
        $link = Given::found($this->invite('zoe@example.org', null, $sound));
        self::assertSelectorTextContains('[data-invitation]', 'département Son');
        $this->create($link, ['first_name' => 'Zoé', 'last_name' => 'Test']);
        $this->em->clear();
        $zoe = Given::found($this->em->getRepository(Person::class)->findOneBy(['email' => 'zoe@example.org']));
        self::assertSame('Son', $zoe->getDepartment()?->getName());
        self::assertFalse($zoe->isSuperAdmin());
        $this->logIn('zoe@example.org');
        $this->client->request('GET', '/fr/personnes');
        self::assertResponseStatusCodeSame(403);

        // Deleting the department cancels a pending invitation: it does not give a super admin account.
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->createQuery('UPDATE '.Person::class.' p SET p.department = NULL')->execute();
        $sound = $em->getRepository(\App\Entity\Department::class)->findOneBy(['name' => 'Son']);
        $link = $this->invite('yann@example.org', null, $sound);
        $em->createQuery('DELETE FROM '.\App\Entity\Department::class.' d')->execute();
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', (string) $link);
        self::assertResponseStatusCodeSame(404);
    }

    public function testANewPersonCreatesTheirAccount(): void
    {
        $link = Given::found($this->invite(' Zoe@Example.org '));
        self::assertSelectorTextContains('.g-flash', 'Invitation envoyée à zoe@example.org');
        self::assertSelectorTextContains('[data-invitation]', 'zoe@example.org');
        self::assertEmailAddressContains(Given::email($this->email), 'To', 'zoe@example.org');
        self::assertEmailTextBodyContains(Given::email($this->email), 'valable 24 heures');

        $this->create($link, ['first_name' => 'Zoé']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role=alert]', 'Indiquez votre nom de famille.');

        $this->create($link, ['first_name' => 'Zoé', 'last_name' => 'Fontaine']);
        self::assertResponseRedirects('/fr/connexion?username=zoe@example.org');
        $zoe = Given::found($this->em->getRepository(Person::class)->findOneBy(['email' => 'zoe@example.org']));
        self::assertSame('ZOÉ', $zoe->getName());
        self::assertSame('Zoé Fontaine', $zoe->getFullName());
        self::assertTrue($zoe->isAdmin());

        $this->logIn('zoe@example.org');
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('header', 'Zoé');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link);
        self::assertResponseStatusCodeSame(404, 'Le lien ne sert qu’une fois.');
    }

    public function testInviteForAnExistingRecord(): void
    {
        $marc = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'MARC']));
        $marc->identify('Marc', 'Perrin');
        $this->em->flush();
        $link = Given::found($this->invite('marc@example.org', 'MARC'));
        self::assertEmailTextBodyContains(Given::email($this->email), 'Bonjour Marc');

        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', $link);
        self::assertCount(0, $crawler->filter('input[name=first_name], input[name=last_name]'), 'Le nom est déjà connu.');
        $this->create($link, []);
        self::assertResponseRedirects('/fr/connexion?username=marc@example.org');
        self::assertCount(2, $this->em->getRepository(Person::class)->findAll());
        $this->logIn('marc@example.org');
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/fr/connexion', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testTheLinkExpiresAfter24Hours(): void
    {
        $link = $this->invite('zoe@example.org');
        self::mockTime('2027-01-11 12:01');
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', (string) $link);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'Ce lien ne marche plus');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
    }

    public function testCancelAndResend(): void
    {
        $first = $this->invite('zoe@example.org');
        $second = $this->invite('zoe@example.org');
        self::assertNotSame($first, $second);
        self::assertCount(1, $this->client->getCrawler()->filter('[data-invitation]'), 'Une nouvelle invitation remplace l’ancienne.');

        $this->client->submit($this->client->getCrawler()->selectButton('Annuler')->form());
        $this->client->followRedirect();
        self::assertSelectorNotExists('[data-invitation]');

        $this->client->getCookieJar()->clear();
        foreach ([$first, $second] as $link) {
            $this->client->request('GET', (string) $link);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testNoInvitationForSomeoneWhoAlreadyHasAnAccount(): void
    {
        self::assertNull($this->invite('iris@example.org'));
        self::assertSelectorTextContains('.g-flash', 'Iris a déjà un compte');
        self::assertCount(0, $this->em->getRepository(Invitation::class)->findAll());
    }

    public function testInvitingIsForAdminsOnly(): void
    {
        $this->client->request('POST', '/fr/personnes/inviter', ['email' => 'zoe@example.org']);
        self::assertResponseRedirects('/fr/connexion');
        self::assertEmailCount(0);
    }
}
