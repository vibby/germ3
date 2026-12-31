<?php

namespace App\Tests\Controller;

use App\Entity\Person;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ConnexionTest extends WebTestCase
{
    use BaseVide;
    use Connexion;

    private const MOT_DE_PASSE = 'un mot de passe solide';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        static::getContainer()->get('cache.rate_limiter')->clear();
        foreach (['IRIS', 'MARC'] as $nom) {
            $personne = new \App\Entity\Person($nom);
            $personne->identify(mb_convert_case($nom, \MB_CASE_TITLE), 'Test');
            $this->em->persist($personne);
        }
        $this->em->flush();
    }

    private function seConnecter(string $identifiant, string $motDePasse): void
    {
        $crawler = $this->client->request('GET', '/connexion');
        $this->client->submit($crawler->selectButton('Se connecter')->form(['identifiant' => $identifiant, 'mot_de_passe' => $motDePasse]));
    }

    /** Un admin ouvre la fiche d'Iris et l'enregistre. */
    private function fiche(array $champs): void
    {
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        $crawler = $this->client->request('GET', '/personnes/'.$iris->getId());
        $formulaire = $crawler->selectButton('Enregistrer')->form();
        $this->client->submit($formulaire, $champs);
    }

    /** Iris a un compte, comme après avoir suivi son invitation. */
    private function irisAdmin(): void
    {
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        $iris->setAdmin(true);
        $iris->setEmail('iris@example.org');
        $iris->setPassword(static::getContainer()->get('security.password_hasher_factory')->getPasswordHasher(\App\Security\Responsable::class)->hash(self::MOT_DE_PASSE));
        $this->em->flush();
    }

    public function testUnePersonneDuGroupeAdminSeConnecte(): void
    {
        self::connecter($this->client);
        // La fiche ne fait pas entrer au groupe admin, et ne donne pas de mot de passe : c'est l'invitation.
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        $crawler = $this->client->request('GET', '/personnes/'.$iris->getId());
        self::assertCount(0, $crawler->filter('input[name="mot_de_passe"], input[name="admin"]'));
        self::assertSelectorTextContains('section[aria-labelledby="acces"]', 'Inviter comme responsable');
        $this->client->request('POST', '/personnes/'.$iris->getId(), ['_token' => $crawler->filter('input[name="_token"]')->attr('value'), 'prenom' => 'Iris', 'nom_de_famille' => 'Test', 'admin' => '1', 'email' => 'iris@example.org', 'mot_de_passe' => self::MOT_DE_PASSE]);
        $this->em->clear();
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        self::assertFalse($iris->isAdmin(), 'Une saisie forgée ne fait pas entrer au groupe.');
        self::assertNull($iris->getPassword());

        $this->irisAdmin();
        $this->client->request('GET', '/personnes');
        self::assertSelectorTextContains('tbody', 'admin');
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        self::assertNotSame(self::MOT_DE_PASSE, $iris->getPassword(), 'Seule l’empreinte est gardée.');
        // Sa fiche n'offre plus l'invitation, mais permet de la déclasser.
        $crawler = $this->client->request('GET', '/personnes/'.$iris->getId());
        self::assertCount(0, $crawler->filter('input[name="admin"]'));
        self::assertSelectorExists('section[aria-labelledby="acces"] button[form="declasser"]');
        self::assertSelectorTextNotContains('main', 'Inviter comme responsable');
        // Enregistrer la fiche ne la fait pas sortir du groupe.
        $this->fiche([]);
        self::assertResponseRedirects('/personnes');
        $this->em->clear();
        self::assertTrue($this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS'])->isAdmin());

        $this->client->request('GET', '/deconnexion');
        $this->client->request('GET', '/planning');
        self::assertResponseRedirects('/connexion');

        $this->seConnecter('iris@example.org', 'pas le bon');
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(401);
        self::assertSelectorTextContains('[role=alert]', 'E-mail ou mot de passe incorrect');
        self::assertInputValueSame('identifiant', 'iris@example.org');

        $this->seConnecter('IRIS@example.org', self::MOT_DE_PASSE);
        self::assertResponseRedirects('/planning');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('header', 'Iris');
        self::assertSelectorExists('header a[href="/deconnexion"]');
    }

    public function testQuitterLeGroupeAdminDeconnecte(): void
    {
        $this->irisAdmin();
        $this->seConnecter('iris@example.org', self::MOT_DE_PASSE);
        $this->client->request('GET', '/personnes');
        self::assertResponseIsSuccessful();

        // Iris ne peut pas se déclasser elle-même (garde-fou) : sa fiche ne le propose pas.
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        $this->client->request('GET', '/personnes/'.$iris->getId());
        self::assertSelectorNotExists('form#declasser');
        // Un autre super admin la déclasse : sa session à elle ne vaut plus rien.
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        $iris->setAdmin(false);
        $iris->setDepartment(null);
        $this->em->flush();
        $this->em->clear();
        $this->client->request('GET', '/personnes');
        self::assertResponseRedirects('/connexion');
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        self::assertNull($iris->getPassword(), 'Le mot de passe est effacé.');
        self::assertSame('iris@example.org', $iris->getEmail());
    }

    public function testChangerLeMotDePasseDeconnecteLesAutresSessions(): void
    {
        $this->irisAdmin();
        $this->seConnecter('iris@example.org', self::MOT_DE_PASSE);

        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        $iris->setPassword(password_hash('autre mot de passe', \PASSWORD_BCRYPT, ['cost' => 4]));
        $this->em->flush();
        $this->client->request('GET', '/personnes');
        self::assertResponseRedirects('/connexion');
    }

    public function testUnePersonneHorsDuGroupeNePeutPasSeConnecter(): void
    {
        $marc = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'MARC']);
        $marc->setEmail('marc@example.org');
        $marc->setPassword(password_hash(self::MOT_DE_PASSE, \PASSWORD_BCRYPT, ['cost' => 4]));
        $this->em->flush();

        $this->seConnecter('marc@example.org', self::MOT_DE_PASSE);
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(401);
    }

    public function testDeuxPersonnesNePartagentPasUnEmail(): void
    {
        $marc = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'MARC']);
        $marc->setEmail('marc@example.org');
        $this->em->flush();
        self::connecter($this->client);
        $this->fiche(['email' => 'MARC@example.org']);
        self::assertSelectorTextContains('[role=alert]', 'déjà celle de Marc');
    }

    public function testLeCompteDeSecoursEtLesEssaisLimites(): void
    {
        $this->seConnecter('admin', 'germ');
        self::assertResponseRedirects('/planning');
        $this->client->restart();

        for ($i = 0; $i < 5; ++$i) {
            $this->seConnecter('admin', 'faux');
        }
        $this->seConnecter('admin', 'germ');
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role=alert]', 'Trop d’essais');
    }
}
