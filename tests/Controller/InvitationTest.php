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
        $this->viderLaBase($this->em);

        $iris = new \App\Entity\Person('IRIS');
        $iris->setAdmin(true);
        $iris->setEmail('iris@example.org');
        $iris->setPassword(password_hash('mot de passe d’iris', \PASSWORD_BCRYPT, ['cost' => 4]));
        $this->em->persist($iris);
        $this->em->persist(new \App\Entity\Person('MARC'));
        $this->em->flush();
    }

    /** @return ?string chemin du lien reçu par e-mail */
    private function inviter(string $email, ?string $fiche = null, ?\App\Entity\Department $departement = null): ?string
    {
        self::connecter($this->client);
        $crawler = $this->client->request('GET', '/personnes/responsables');
        $form = $crawler->selectButton('Envoyer l’invitation')->form(['email' => $email]);
        if (null !== $departement) {
            $form['departement']->select((string) $departement->getId());
        }
        if (null !== $fiche) {
            $form['personne']->select((string) $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => $fiche])->getId());
        }
        $this->client->submit($form);
        self::assertResponseRedirects('/personnes/responsables#inviter');
        $this->email = self::getMailerMessage();
        $lien = null === $this->email ? null : $this->lienRecu();
        $this->client->followRedirect();

        return $lien;
    }

    public function testLInvitationPartDansLaLangueDeLaFiche(): void
    {
        $marc = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'MARC']);
        $marc->setLanguage('es');
        $this->em->flush();

        // Le responsable lit l'interface en anglais : l'e-mail part tout de même en espagnol.
        $this->client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('langue', 'en'));
        self::connecter($this->client);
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

    private function lienRecu(): string
    {
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailCount(1);
        preg_match('#http://localhost(/invitation/[A-Za-z0-9_-]+)#', (string) $email->getTextBody(), $m);

        return $m[1];
    }

    private function creer(string $lien, array $champs): void
    {
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', $lien);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Créer mon compte')->form($champs + ['mot_de_passe' => self::MOT_DE_PASSE, 'confirmation' => self::MOT_DE_PASSE]));
    }

    private function seConnecter(string $email): void
    {
        $crawler = $this->client->request('GET', '/connexion');
        $this->client->submit($crawler->selectButton('Se connecter')->form(['identifiant' => $email, 'mot_de_passe' => self::MOT_DE_PASSE]));
    }

    public function testInviterDepuisLaFiche(): void
    {
        self::connecter($this->client);
        $son = new \App\Entity\Department('Son');
        $this->em->persist($son);
        $marc = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'MARC']);
        $marc->setEmail('marc@example.org');
        $this->em->flush();
        $crawler = $this->client->request('GET', '/personnes/'.$marc->getId());
        $formulaire = $crawler->selectButton('Envoyer l’invitation')->form();
        self::assertSame('marc@example.org', $formulaire['email']->getValue(), 'Son adresse est proposée.');
        $formulaire['departement']->select((string) $son->getId());
        $this->client->submit($formulaire);
        self::assertResponseRedirects('/personnes/'.$marc->getId().'#acces');
        $lien = $this->lienRecu();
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
        $this->client->request('GET', $lien);
        self::assertResponseStatusCodeSame(404);

        self::connecter($this->client);
        $crawler = $this->client->request('GET', '/personnes/'.$marc->getId());
        $this->client->submit($crawler->selectButton('Envoyer l’invitation')->form());
        $lien = $this->lienRecu();
        // Sa fiche venait du planning : il complète son nom de famille, le prénom est proposé.
        $this->creer($lien, []);
        self::assertResponseStatusCodeSame(422);
        self::assertInputValueSame('prenom', 'Marc');
        $this->creer($lien, ['nom_de_famille' => 'Perrin']);
        self::assertResponseRedirects('/connexion?identifiant=marc@example.org');
        $this->em->clear();
        $marc = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'MARC']);
        self::assertTrue($marc->canLogIn());
        self::assertTrue($marc->isSuperAdmin(), 'Aucun département choisi cette fois.');
        self::assertSame('Marc Perrin', $marc->getFullName());
    }

    public function testUnResponsableInviteDansUnDepartement(): void
    {
        $son = new \App\Entity\Department('Son');
        $this->em->persist($son);
        $this->em->flush();
        $lien = $this->inviter('zoe@example.org', null, $son);
        self::assertSelectorTextContains('[data-invitation]', 'département Son');
        $this->creer($lien, ['prenom' => 'Zoé', 'nom_de_famille' => 'Test']);
        $this->em->clear();
        $zoe = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['email' => 'zoe@example.org']);
        self::assertSame('Son', $zoe->getDepartment()?->getName());
        self::assertFalse($zoe->isSuperAdmin());
        $this->seConnecter('zoe@example.org');
        $this->client->request('GET', '/personnes');
        self::assertResponseStatusCodeSame(403);

        // Supprimer le département annule une invitation en attente : elle ne donne pas un compte super admin.
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->createQuery('UPDATE '.\App\Entity\Person::class.' p SET p.department = NULL')->execute();
        $son = $em->getRepository(\App\Entity\Department::class)->findOneBy(['name' => 'Son']);
        $lien = $this->inviter('yann@example.org', null, $son);
        $em->createQuery('DELETE FROM '.\App\Entity\Department::class.' d')->execute();
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $lien);
        self::assertResponseStatusCodeSame(404);
    }

    public function testUneNouvellePersonneCreeSonCompte(): void
    {
        $lien = $this->inviter(' Zoe@Example.org ');
        self::assertSelectorTextContains('.g-flash', 'Invitation envoyée à zoe@example.org');
        self::assertSelectorTextContains('[data-invitation]', 'zoe@example.org');
        self::assertEmailAddressContains($this->email, 'To', 'zoe@example.org');
        self::assertEmailTextBodyContains($this->email, 'valable 24 heures');

        $this->creer($lien, ['prenom' => 'Zoé']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role=alert]', 'Indiquez votre nom de famille.');

        $this->creer($lien, ['prenom' => 'Zoé', 'nom_de_famille' => 'Fontaine']);
        self::assertResponseRedirects('/connexion?identifiant=zoe@example.org');
        $zoe = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['email' => 'zoe@example.org']);
        self::assertSame('ZOÉ', $zoe->getName());
        self::assertSame('Zoé Fontaine', $zoe->getFullName());
        self::assertTrue($zoe->isAdmin());

        $this->seConnecter('zoe@example.org');
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('header', 'Zoé');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $lien);
        self::assertResponseStatusCodeSame(404, 'Le lien ne sert qu’une fois.');
    }

    public function testInviterPourUneFicheExistante(): void
    {
        $marc = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'MARC']);
        $marc->identify('Marc', 'Perrin');
        $this->em->flush();
        $lien = $this->inviter('marc@example.org', 'MARC');
        self::assertEmailTextBodyContains($this->email, 'Bonjour Marc');

        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', $lien);
        self::assertCount(0, $crawler->filter('input[name=prenom], input[name=nom_de_famille]'), 'Le nom est déjà connu.');
        $this->creer($lien, []);
        self::assertResponseRedirects('/connexion?identifiant=marc@example.org');
        self::assertCount(2, $this->em->getRepository(\App\Entity\Person::class)->findAll());
        $this->seConnecter('marc@example.org');
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/connexion', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testLeLienExpireApres24Heures(): void
    {
        $lien = $this->inviter('zoe@example.org');
        self::mockTime('2027-01-11 12:01');
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $lien);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'Ce lien ne marche plus');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
    }

    public function testAnnulerEtRenvoyer(): void
    {
        $premier = $this->inviter('zoe@example.org');
        $second = $this->inviter('zoe@example.org');
        self::assertNotSame($premier, $second);
        self::assertCount(1, $this->client->getCrawler()->filter('[data-invitation]'), 'Une nouvelle invitation remplace l’ancienne.');

        $this->client->submit($this->client->getCrawler()->selectButton('Annuler')->form());
        $this->client->followRedirect();
        self::assertSelectorNotExists('[data-invitation]');

        $this->client->getCookieJar()->clear();
        foreach ([$premier, $second] as $lien) {
            $this->client->request('GET', $lien);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testPasDInvitationPourQuelquUnQuiADejaUnCompte(): void
    {
        self::assertNull($this->inviter('iris@example.org'));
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
