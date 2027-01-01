<?php

namespace App\Tests\Controller;

use App\Entity\Invitation;
use App\Entity\Person;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;

final class InvitationTest extends WebTestCase
{
    use BaseVide;
    use ClockSensitiveTrait;
    use Connexion;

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

        $iris = new \App\Entity\Person('IRIS');
        $iris->setAdmin(true);
        $iris->setEmail('iris@example.org');
        $iris->setPassword(password_hash('mot de passe d’iris', \PASSWORD_BCRYPT, ['cost' => 4]));
        $this->em->persist($iris);
        $this->em->persist(new \App\Entity\Person('MARC'));
        $this->em->flush();
    }

    /** @return ?string chemin du lien reçu par e-mail */
    private function invite(string $email, ?string $record = null, ?\App\Entity\Department $department = null): ?string
    {
        self::connect($this->client);
        $crawler = $this->client->request('GET', '/personnes/responsables');
        $form = $crawler->selectButton('Envoyer l’invitation')->form(['email' => $email]);
        if (null !== $department) {
            $form['departement']->select((string) $department->getId());
        }
        if (null !== $record) {
            $form['personne']->select((string) $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => $record])->getId());
        }
        $this->client->submit($form);
        self::assertResponseRedirects('/personnes/responsables#inviter');
        $this->email = self::getMailerMessage();
        $link = null === $this->email ? null : $this->receivedLink();
        $this->client->followRedirect();

        return $link;
    }

    public function testLInvitationPartDansLaLangueDeLaFiche(): void
    {
        $marc = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'MARC']);
        $marc->setLanguage('es');
        $this->em->flush();

        // Le responsable lit l'interface en anglais : l'e-mail part tout de même en espagnol.
        $this->client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('langue', 'en'));
        self::connect($this->client);
        $this->client->request('GET', '/personnes/responsables');
        self::assertResponseRedirects('/en/people/coordinators');
        $crawler = $this->client->followRedirect();
        $form = $crawler->selectButton('Send the invitation')->form(['email' => 'marc@example.org']);
        $form['personne']->select((string) $marc->getId());
        $this->client->submit($form);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('germ: cree su cuenta', $email->getSubject());
        self::assertStringContainsString('<html lang="es">', (string) $email->getHtmlBody());

        // Une adresse sans fiche : en français.
        $crawler = $this->client->request('GET', '/en/people/coordinators');
        $this->client->submit($crawler->selectButton('Send the invitation')->form(['email' => 'nouveau@example.org']));
        self::assertSame('germ : créer votre compte', self::getMailerMessage()?->getSubject());
    }

    private ?Email $email = null;

    private function receivedLink(): string
    {
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailCount(1);
        preg_match('#http://localhost(/invitation/[A-Za-z0-9_-]+)#', (string) $email->getTextBody(), $m);

        return $m[1];
    }

    private function create(string $link, array $fields): void
    {
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Créer mon compte')->form($fields + ['mot_de_passe' => self::MOT_DE_PASSE, 'confirmation' => self::MOT_DE_PASSE]));
    }

    private function logIn(string $email): void
    {
        $crawler = $this->client->request('GET', '/connexion');
        $this->client->submit($crawler->selectButton('Se connecter')->form(['identifiant' => $email, 'mot_de_passe' => self::MOT_DE_PASSE]));
    }

    public function testInviterDepuisLaFiche(): void
    {
        self::connect($this->client);
        $sound = new \App\Entity\Department('Son');
        $this->em->persist($sound);
        $marc = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'MARC']);
        $marc->setEmail('marc@example.org');
        $this->em->flush();
        $crawler = $this->client->request('GET', '/personnes/'.$marc->getId());
        $form = $crawler->selectButton('Envoyer l’invitation')->form();
        self::assertSame('marc@example.org', $form['email']->getValue(), 'Son adresse est proposée.');
        $form['departement']->select((string) $sound->getId());
        $this->client->submit($form);
        self::assertResponseRedirects('/personnes/'.$marc->getId().'#acces');
        $link = $this->receivedLink();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'Invitation envoyée à marc@example.org');
        self::assertSelectorTextContains('[data-invitation]', 'département Son');
        self::assertCount(1, $crawler->selectButton('Renvoyer l’invitation'));

        // Annulée depuis la fiche, puis renvoyée : seul le dernier lien marche.
        $this->client->submit($crawler->selectButton('Annuler l’invitation')->form());
        self::assertResponseRedirects('/personnes/'.$marc->getId().'#acces');
        $crawler = $this->client->followRedirect();
        self::assertSelectorNotExists('[data-invitation]');
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link);
        self::assertResponseStatusCodeSame(404);

        self::connect($this->client);
        $crawler = $this->client->request('GET', '/personnes/'.$marc->getId());
        $this->client->submit($crawler->selectButton('Envoyer l’invitation')->form());
        $link = $this->receivedLink();
        // Sa fiche venait du planning : il complète son nom de famille, le prénom est proposé.
        $this->create($link, []);
        self::assertResponseStatusCodeSame(422);
        self::assertInputValueSame('prenom', 'Marc');
        $this->create($link, ['nom_de_famille' => 'Perrin']);
        self::assertResponseRedirects('/connexion?identifiant=marc@example.org');
        $this->em->clear();
        $marc = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'MARC']);
        self::assertTrue($marc->canLogIn());
        self::assertTrue($marc->isSuperAdmin(), 'Aucun département choisi cette fois.');
        self::assertSame('Marc Perrin', $marc->getFullName());
    }

    public function testUnResponsableInviteDansUnDepartement(): void
    {
        $sound = new \App\Entity\Department('Son');
        $this->em->persist($sound);
        $this->em->flush();
        $link = $this->invite('zoe@example.org', null, $sound);
        self::assertSelectorTextContains('[data-invitation]', 'département Son');
        $this->create($link, ['prenom' => 'Zoé', 'nom_de_famille' => 'Test']);
        $this->em->clear();
        $zoe = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['email' => 'zoe@example.org']);
        self::assertSame('Son', $zoe->getDepartment()?->getName());
        self::assertFalse($zoe->isSuperAdmin());
        $this->logIn('zoe@example.org');
        $this->client->request('GET', '/personnes');
        self::assertResponseStatusCodeSame(403);

        // Supprimer le département annule une invitation en attente : elle ne donne pas un compte super admin.
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->createQuery('UPDATE '.\App\Entity\Person::class.' p SET p.department = NULL')->execute();
        $sound = $em->getRepository(\App\Entity\Department::class)->findOneBy(['name' => 'Son']);
        $link = $this->invite('yann@example.org', null, $sound);
        $em->createQuery('DELETE FROM '.\App\Entity\Department::class.' d')->execute();
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link);
        self::assertResponseStatusCodeSame(404);
    }

    public function testUneNouvellePersonneCreeSonCompte(): void
    {
        $link = $this->invite(' Zoe@Example.org ');
        self::assertSelectorTextContains('.g-flash', 'Invitation envoyée à zoe@example.org');
        self::assertSelectorTextContains('[data-invitation]', 'zoe@example.org');
        self::assertEmailAddressContains($this->email, 'To', 'zoe@example.org');
        self::assertEmailTextBodyContains($this->email, 'valable 24 heures');

        $this->create($link, ['prenom' => 'Zoé']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role=alert]', 'Indiquez votre nom de famille.');

        $this->create($link, ['prenom' => 'Zoé', 'nom_de_famille' => 'Fontaine']);
        self::assertResponseRedirects('/connexion?identifiant=zoe@example.org');
        $zoe = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['email' => 'zoe@example.org']);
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

    public function testInviterPourUneFicheExistante(): void
    {
        $marc = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'MARC']);
        $marc->identify('Marc', 'Perrin');
        $this->em->flush();
        $link = $this->invite('marc@example.org', 'MARC');
        self::assertEmailTextBodyContains($this->email, 'Bonjour Marc');

        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', $link);
        self::assertCount(0, $crawler->filter('input[name=prenom], input[name=nom_de_famille]'), 'Le nom est déjà connu.');
        $this->create($link, []);
        self::assertResponseRedirects('/connexion?identifiant=marc@example.org');
        self::assertCount(2, $this->em->getRepository(\App\Entity\Person::class)->findAll());
        $this->logIn('marc@example.org');
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/connexion', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testLeLienExpireApres24Heures(): void
    {
        $link = $this->invite('zoe@example.org');
        self::mockTime('2027-01-11 12:01');
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'Ce lien ne marche plus');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
    }

    public function testAnnulerEtRenvoyer(): void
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
            $this->client->request('GET', $link);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testPasDInvitationPourQuelquUnQuiADejaUnCompte(): void
    {
        self::assertNull($this->invite('iris@example.org'));
        self::assertSelectorTextContains('.g-flash', 'Iris a déjà un compte');
        self::assertCount(0, $this->em->getRepository(Invitation::class)->findAll());
    }

    public function testInviterEstReserveAuxAdmins(): void
    {
        $this->client->request('POST', '/personnes/inviter', ['email' => 'zoe@example.org']);
        self::assertResponseRedirects('/connexion');
        self::assertEmailCount(0);
    }
}
