<?php

namespace App\Tests\Controller;

use App\Entity\Person;
use App\Tests\Support\BaseVide;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;

final class MotDePasseOublieTest extends WebTestCase
{
    use BaseVide;
    use ClockSensitiveTrait;

    private const NOUVEAU = 'un tout nouveau mot de passe';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        self::mockTime('2027-01-10 12:00');
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        static::getContainer()->get('cache.rate_limiter')->clear();

        $iris = new \App\Entity\Person('IRIS');
        $iris->setAdmin(true);
        $iris->setEmail('iris@example.org');
        $iris->setPassword(password_hash('ancien mot de passe', \PASSWORD_BCRYPT, ['cost' => 4]));
        $marc = new \App\Entity\Person('MARC');
        $marc->setEmail('marc@example.org');
        $this->em->persist($iris);
        $this->em->persist($marc);
        $this->em->flush();
    }

    private function demander(string $email): void
    {
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $this->client->submit($crawler->selectButton('Recevoir le lien')->form(['email' => $email]));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[role=status]', 'Si cette adresse est celle d’un responsable');
    }

    private function lienRecu(): string
    {
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        preg_match('#http://localhost(/mot-de-passe/[A-Za-z0-9_-]+)#', (string) $email->getTextBody(), $m);

        return $m[1];
    }

    private function seConnecter(string $motDePasse): void
    {
        $crawler = $this->client->request('GET', '/connexion');
        $this->client->submit($crawler->selectButton('Se connecter')->form(['identifiant' => 'iris@example.org', 'mot_de_passe' => $motDePasse]));
    }

    public function testChoisirUnNouveauMotDePasse(): void
    {
        $crawler = $this->client->request('GET', '/connexion');
        $this->client->click($crawler->selectLink('Mot de passe oublié ?')->link());
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');

        $this->demander(' Iris@Example.org ');
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertEmailAddressContains($email, 'To', 'iris@example.org');
        self::assertEmailTextBodyContains($email, 'Bonjour Iris');
        $lien = $this->lienRecu();

        $crawler = $this->client->request('GET', $lien);
        self::assertSelectorTextContains('main', 'Bonjour Iris');
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['mot_de_passe' => self::NOUVEAU, 'confirmation' => 'autre chose']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role=alert]', 'différentes');
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['mot_de_passe' => 'court', 'confirmation' => 'court']));
        self::assertSelectorTextContains('[role=alert]', 'au moins 10 caractères');

        $this->client->submit($crawler->selectButton('Enregistrer')->form(['mot_de_passe' => self::NOUVEAU, 'confirmation' => self::NOUVEAU]));
        self::assertResponseRedirects('/connexion?identifiant=iris@example.org');
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role=status]', 'Mot de passe changé');
        self::assertInputValueSame('identifiant', 'iris@example.org');

        // Le lien ne sert qu'une fois.
        $this->client->request('GET', $lien);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'Ce lien ne marche plus');

        $this->seConnecter('ancien mot de passe');
        self::assertResponseRedirects('/connexion');
        $this->seConnecter(self::NOUVEAU);
        self::assertResponseRedirects('/planning');
    }

    public function testLeLienExpireAuBoutDUneHeure(): void
    {
        $this->demander('iris@example.org');
        $lien = $this->lienRecu();
        self::mockTime('2027-01-10 13:01');
        $this->client->request('GET', $lien);
        self::assertResponseStatusCodeSame(404);
    }

    public function testRienPourUneAdresseInconnueOuHorsDuGroupe(): void
    {
        $this->demander('personne@example.org');
        $this->demander('marc@example.org');
        self::assertEmailCount(0);
    }

    public function testTroisEmailsParHeureAuPlus(): void
    {
        $envoyes = 0;
        for ($i = 0; $i < 5; ++$i) {
            $this->demander('iris@example.org');
            $envoyes += \count(self::getMailerMessages());
        }
        self::assertSame(3, $envoyes);
    }

    public function testQuitterLeGroupeAnnuleLeLien(): void
    {
        $this->demander('iris@example.org');
        $lien = $this->lienRecu();
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        $iris->setAdmin(false);
        $this->em->flush();
        $this->client->request('GET', $lien);
        self::assertResponseStatusCodeSame(404);
    }
}
