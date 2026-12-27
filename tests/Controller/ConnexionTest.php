<?php

namespace App\Tests\Controller;

use App\Entity\Personne;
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
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        static::getContainer()->get('cache.rate_limiter')->clear();
        $this->em->persist(new Personne('IRIS'));
        $this->em->persist(new Personne('MARC'));
        $this->em->flush();
    }

    private function seConnecter(string $identifiant, string $motDePasse): void
    {
        $crawler = $this->client->request('GET', '/connexion');
        $this->client->submit($crawler->selectButton('Se connecter')->form(['identifiant' => $identifiant, 'mot_de_passe' => $motDePasse]));
    }

    /** Un admin ouvre la fiche d'Iris et règle sa connexion. */
    private function fiche(array $champs): void
    {
        $iris = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'IRIS']);
        $crawler = $this->client->request('GET', '/personnes/'.$iris->getId());
        $formulaire = $crawler->selectButton('Enregistrer')->form();
        if ($champs['admin'] ?? false) {
            $formulaire['admin']->tick();
        } else {
            $formulaire['admin']->untick();
        }
        unset($champs['admin']);
        $this->client->submit($formulaire, $champs);
    }

    public function testUnePersonneDuGroupeAdminSeConnecte(): void
    {
        self::connecter($this->client);
        $this->fiche(['admin' => true, 'email' => 'Iris@Example.org']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role=alert]', 'Choisissez un mot de passe');
        $this->fiche(['admin' => true, 'email' => 'iris@example.org', 'mot_de_passe' => 'court']);
        self::assertSelectorTextContains('[role=alert]', 'au moins 10 caractères');
        $this->fiche(['admin' => true, 'email' => ' Iris@Example.org ', 'mot_de_passe' => self::MOT_DE_PASSE]);
        self::assertResponseRedirects('/personnes');
        $this->client->followRedirect();
        self::assertSelectorTextContains('tbody', 'admin');

        $iris = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'IRIS']);
        self::assertSame('iris@example.org', $iris->getEmail());
        self::assertNotSame(self::MOT_DE_PASSE, $iris->getMotDePasse(), 'Seule l’empreinte est gardée.');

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
        self::connecter($this->client);
        $this->fiche(['admin' => true, 'email' => 'iris@example.org', 'mot_de_passe' => self::MOT_DE_PASSE]);
        $this->client->restart();
        $this->seConnecter('iris@example.org', self::MOT_DE_PASSE);
        $this->client->request('GET', '/personnes');
        self::assertResponseIsSuccessful();

        // Iris se retire elle-même du groupe : sa session ne vaut plus rien.
        $this->fiche(['admin' => false]);
        $this->client->request('GET', '/personnes');
        self::assertResponseRedirects('/connexion');
        $iris = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'IRIS']);
        self::assertNull($iris->getMotDePasse(), 'Le mot de passe est effacé.');
        self::assertSame('iris@example.org', $iris->getEmail());
    }

    public function testChangerLeMotDePasseDeconnecteLesAutresSessions(): void
    {
        self::connecter($this->client);
        $this->fiche(['admin' => true, 'email' => 'iris@example.org', 'mot_de_passe' => self::MOT_DE_PASSE]);
        $this->client->restart();
        $this->seConnecter('iris@example.org', self::MOT_DE_PASSE);

        $iris = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'IRIS']);
        $iris->definirMotDePasse(password_hash('autre mot de passe', \PASSWORD_BCRYPT, ['cost' => 4]));
        $this->em->flush();
        $this->client->request('GET', '/personnes');
        self::assertResponseRedirects('/connexion');
    }

    public function testUnePersonneHorsDuGroupeNePeutPasSeConnecter(): void
    {
        $marc = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'MARC']);
        $marc->setEmail('marc@example.org');
        $marc->definirMotDePasse(password_hash(self::MOT_DE_PASSE, \PASSWORD_BCRYPT, ['cost' => 4]));
        $this->em->flush();

        $this->seConnecter('marc@example.org', self::MOT_DE_PASSE);
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(401);
    }

    public function testDeuxPersonnesNePartagentPasUnEmail(): void
    {
        $marc = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'MARC']);
        $marc->setEmail('marc@example.org');
        $this->em->flush();
        self::connecter($this->client);
        $this->fiche(['admin' => true, 'email' => 'MARC@example.org', 'mot_de_passe' => self::MOT_DE_PASSE]);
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
