<?php

namespace App\Tests\Controller;

use App\Entity\MessageRecu;
use App\Entity\MessageWhatsapp;
use App\Entity\Personne;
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
        $personne = new Personne('Iris');
        $this->em->persist($personne);
        $this->em->persist(new MessageWhatsapp($personne, new \DateTimeImmutable('2027-01-16'), 'Rappel'));
        $this->em->persist(new MessageRecu('ancien', null, null, null, '', 'vieux', new \DateTimeImmutable('-13 months')));
        $this->em->persist(new MessageRecu('recent', $personne, null, null, '', 'récent', new \DateTimeImmutable('-11 months')));
        $this->em->flush();

        $this->lancer();
        self::assertSame(['recent'], array_map(fn (MessageRecu $m) => $m->getIdentifiant(), $this->em->getRepository(MessageRecu::class)->findAll()));
        self::assertSame(1, $this->em->getRepository(MessageWhatsapp::class)->count([]));

        self::mockTime('+13 months');
        $this->lancer();
        self::assertSame(0, $this->em->getRepository(MessageRecu::class)->count([]));
        self::assertSame(0, $this->em->getRepository(MessageWhatsapp::class)->count([]));
        self::assertSame(1, $this->em->getRepository(Personne::class)->count([]));
    }

    private function lancer(): void
    {
        $commande = new CommandTester((new Application(static::$kernel))->find('germ:synchroniser'));
        self::assertSame(0, $commande->execute([]));
    }
}
