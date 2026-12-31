<?php

namespace App\Tests\Controller;

use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;

final class ConfidentialiteTest extends WebTestCase
{
    use BaseVide;
    use Connexion;
    use ClockSensitiveTrait;

    private const SAISIE = ['responsable' => 'Association Exemple', 'email' => 'contact@example.org', 'adresse' => '1 rue de l’Exemple, 44000 Nantes'];

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
    }

    public function testPagePubliqueUneFoisLesCoordonneesSaisies(): void
    {
        $this->client->request('GET', '/confidentialite');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('footer a[href="/confidentialite"]');

        self::connecter($this->client);
        $this->client->request('GET', '/parametres');
        $this->client->submitForm('Enregistrer les coordonnées', self::SAISIE);
        self::assertResponseRedirects('/parametres');

        $this->client->restart();
        // Le pied de la page d'accueil mène à la politique.
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('footer a[href="/confidentialite"]', 'Politique de confidentialité');
        // Le nom de l'organisation, tel qu'enregistré, sous le titre et dans le pied.
        self::assertAnySelectorTextContains('.o-kicker', 'Association Exemple');
        self::assertSelectorTextContains('footer .g-asso', 'Association Exemple');
        $this->client->request('GET', '/confidentialite');
        self::assertResponseIsSuccessful();
        foreach (self::SAISIE as $valeur) {
            self::assertSelectorTextContains('article', $valeur);
        }
        self::assertSelectorNotExists('.c-primary-nav');
        self::assertSelectorTextContains('#google', 'Les données Google');
        self::assertSelectorTextContains('article', 'auth/drive.file');
        self::assertSelectorTextContains('article', 'including the Limited Use requirements');
        // Le reste demande toujours le mot de passe.
        $this->client->getCookieJar()->clear();
        foreach (['/planning', '/parametres', '/personnes'] as $adresse) {
            $this->client->request('GET', $adresse);
            self::assertResponseRedirects('/connexion');
        }
    }

    public function testMentionsLegalesUneFoisToutSaisi(): void
    {
        $mentions = ['directeur' => 'Dominique Exemple', 'hebergeur' => 'Hébergeur Exemple', 'hebergeur_adresse' => '2 rue de l’Hébergeur, 75000 Paris', 'hebergeur_telephone' => '01 00 00 00 00'];
        self::connecter($this->client);
        $this->client->request('GET', '/parametres');
        self::assertSelectorTextContains('#confidentialite', 'Informations légales');

        // Les mentions seules ne suffisent pas : l'éditeur, c'est le responsable.
        $this->client->submitForm('Enregistrer les mentions légales', $mentions);
        self::assertResponseRedirects('/parametres#confidentialite');
        $this->client->request('GET', '/mentions-legales');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/parametres');
        $this->client->submitForm('Enregistrer les coordonnées', self::SAISIE);
        $this->client->restart();
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('footer a[href="/mentions-legales"]', 'Mentions légales');
        $this->client->request('GET', '/mentions-legales');
        self::assertResponseIsSuccessful();
        foreach ([...array_values($mentions), ...array_values(self::SAISIE)] as $valeur) {
            self::assertSelectorTextContains('article', $valeur);
        }
        self::assertSelectorExists('article a[href="/confidentialite"]');
    }

    public function testRefuseDesMentionsIncompletes(): void
    {
        self::connecter($this->client);
        $this->client->request('GET', '/parametres');
        $this->client->submitForm('Enregistrer les coordonnées', self::SAISIE);
        $this->client->request('GET', '/parametres');
        $this->client->submitForm('Enregistrer les mentions légales', ['directeur' => 'Dominique Exemple', 'hebergeur' => '', 'hebergeur_adresse' => 'x', 'hebergeur_telephone' => 'x']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Indiquez le directeur de la publication');
        $this->client->request('GET', '/mentions-legales');
        self::assertResponseStatusCodeSame(404);
    }

    public function testRefuseUnEmailInvalide(): void
    {
        self::connecter($this->client);
        $this->client->request('GET', '/parametres');
        $this->client->submitForm('Enregistrer les coordonnées', ['email' => 'pas-un-email'] + self::SAISIE);
        $this->client->request('GET', '/confidentialite');
        self::assertResponseStatusCodeSame(404);
    }

    public function testLaTacheHoraireEffaceLesMessagesDePlusDUnAn(): void
    {
        $personne = new \App\Entity\Person('Iris');
        $this->em->persist($personne);
        $this->em->persist(new \App\Entity\SentMessage($personne, new \DateTimeImmutable('2027-01-16'), 'Rappel'));
        $this->em->persist(new \App\Entity\ReceivedMessage('ancien', null, null, null, '', 'vieux', new \DateTimeImmutable('-13 months')));
        $this->em->persist(new \App\Entity\ReceivedMessage('recent', $personne, null, null, '', 'récent', new \DateTimeImmutable('-11 months')));
        $this->em->flush();

        $this->lancer();
        self::assertSame(['recent'], array_map(fn (\App\Entity\ReceivedMessage $m) => $m->getExternalId(), $this->em->getRepository(\App\Entity\ReceivedMessage::class)->findAll()));
        self::assertSame(1, $this->em->getRepository(\App\Entity\SentMessage::class)->count([]));

        self::mockTime('+13 months');
        $this->lancer();
        self::assertSame(0, $this->em->getRepository(\App\Entity\ReceivedMessage::class)->count([]));
        self::assertSame(0, $this->em->getRepository(\App\Entity\SentMessage::class)->count([]));
        self::assertSame(1, $this->em->getRepository(\App\Entity\Person::class)->count([]));
    }

    private function lancer(): void
    {
        $commande = new CommandTester((new Application(static::$kernel))->find('germ:synchroniser'));
        self::assertSame(0, $commande->execute([]));
    }
}
