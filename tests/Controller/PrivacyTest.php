<?php

namespace App\Tests\Controller;

use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;

final class PrivacyTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;
    use ClockSensitiveTrait;

    private const SAISIE = ['coordinator' => 'Association Exemple', 'email' => 'contact@example.org', 'address' => '1 rue de l’Exemple, 44000 Nantes'];

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
    }

    public function testPublicPageOnceTheContactDetailsAreFilledIn(): void
    {
        $this->client->request('GET', '/confidentialite');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('footer a[href="/confidentialite"]');

        self::connect($this->client);
        $this->client->request('GET', '/parametres');
        $this->client->submitForm('Enregistrer les coordonnées', self::SAISIE);
        self::assertResponseRedirects('/parametres');

        $this->client->restart();
        // The home page's footer leads to the policy.
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('footer a[href="/confidentialite"]', 'Politique de confidentialité');
        // The organisation's name, as saved, under the title and in the footer.
        self::assertAnySelectorTextContains('.o-kicker', 'Association Exemple');
        self::assertSelectorTextContains('footer .g-org', 'Association Exemple');
        $this->client->request('GET', '/confidentialite');
        self::assertResponseIsSuccessful();
        foreach (self::SAISIE as $value) {
            self::assertSelectorTextContains('article', $value);
        }
        self::assertSelectorNotExists('.c-primary-nav');
        self::assertSelectorTextContains('#google', 'Les données Google');
        self::assertSelectorTextContains('article', 'auth/drive.file');
        self::assertSelectorTextContains('article', 'including the Limited Use requirements');
        // The rest still asks for the password.
        $this->client->getCookieJar()->clear();
        foreach (['/planning', '/parametres', '/personnes'] as $address) {
            $this->client->request('GET', $address);
            self::assertResponseRedirects('/connexion');
        }
    }

    public function testLegalNoticeOnceEverythingIsFilledIn(): void
    {
        $notices = ['director' => 'Dominique Exemple', 'host' => 'Hébergeur Exemple', 'host_address' => '2 rue de l’Hébergeur, 75000 Paris', 'host_phone' => '01 00 00 00 00'];
        self::connect($this->client);
        $this->client->request('GET', '/parametres');
        self::assertSelectorTextContains('#confidentialite', 'Informations légales');

        // The legal notices alone are not enough: the publisher is the coordinator.
        $this->client->submitForm('Enregistrer les mentions légales', $notices);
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
        foreach ([...array_values($notices), ...array_values(self::SAISIE)] as $value) {
            self::assertSelectorTextContains('article', $value);
        }
        self::assertSelectorExists('article a[href="/confidentialite"]');
    }

    public function testRefusesIncompleteNotices(): void
    {
        self::connect($this->client);
        $this->client->request('GET', '/parametres');
        $this->client->submitForm('Enregistrer les coordonnées', self::SAISIE);
        $this->client->request('GET', '/parametres');
        $this->client->submitForm('Enregistrer les mentions légales', ['director' => 'Dominique Exemple', 'host' => '', 'host_address' => 'x', 'host_phone' => 'x']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Indiquez le directeur de la publication');
        $this->client->request('GET', '/mentions-legales');
        self::assertResponseStatusCodeSame(404);
    }

    public function testRefusesAnInvalidEmail(): void
    {
        self::connect($this->client);
        $this->client->request('GET', '/parametres');
        $this->client->submitForm('Enregistrer les coordonnées', ['email' => 'pas-un-email'] + self::SAISIE);
        $this->client->request('GET', '/confidentialite');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheHourlyTaskErasesMessagesOlderThanAYear(): void
    {
        $person = new \App\Entity\Person('Iris');
        $this->em->persist($person);
        $this->em->persist(new \App\Entity\SentMessage($person, new \DateTimeImmutable('2027-01-16'), 'Rappel'));
        $this->em->persist(new \App\Entity\ReceivedMessage('ancien', null, null, null, '', 'vieux', new \DateTimeImmutable('-13 months')));
        $this->em->persist(new \App\Entity\ReceivedMessage('recent', $person, null, null, '', 'récent', new \DateTimeImmutable('-11 months')));
        $this->em->flush();

        $this->launch();
        self::assertSame(['recent'], array_map(fn (\App\Entity\ReceivedMessage $m) => $m->getExternalId(), $this->em->getRepository(\App\Entity\ReceivedMessage::class)->findAll()));
        self::assertSame(1, $this->em->getRepository(\App\Entity\SentMessage::class)->count([]));

        self::mockTime('+13 months');
        $this->launch();
        self::assertSame(0, $this->em->getRepository(\App\Entity\ReceivedMessage::class)->count([]));
        self::assertSame(0, $this->em->getRepository(\App\Entity\SentMessage::class)->count([]));
        self::assertSame(1, $this->em->getRepository(\App\Entity\Person::class)->count([]));
    }

    private function launch(): void
    {
        $command = new CommandTester((new Application(static::$kernel))->find('germ:synchroniser'));
        self::assertSame(0, $command->execute([]));
    }
}
