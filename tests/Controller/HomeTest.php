<?php

namespace App\Tests\Controller;

use App\Privacy\ContactDetails;
use App\Support\Values;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Given;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HomeTest extends WebTestCase
{
    use EmptyDatabase;
    use \App\Tests\Support\Login;

    public function testPublicPageWithLoginAndPrivacy(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $client->disableReboot();
        $this->emptyDatabase(static::getContainer()->get(EntityManagerInterface::class));

        $crawler = $client->request('GET', '/fr');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'planning des services de l’église');
        self::assertSelectorNotExists('.c-primary-nav');
        self::assertSelectorTextNotContains('footer', 'Édité par');
        self::assertSame('fENy5ixuH9TStwlHBMDsdhe_dX6Te4TlXfd0Qw4JA6Q', $crawler->filter('head meta[name="google-site-verification"]')->attr('content'));
        self::assertSame('/fr/planning', $crawler->selectLink('Admin')->attr('href'));
        self::assertCount(1, $crawler->filter('a[href="/fr/planning"]'), 'Un seul lien vers l’administration.');
        self::assertCount(0, $crawler->selectLink('Politique de confidentialité'), 'Pas de lien vers une page encore vide.');

        static::getContainer()->get(ContactDetails::class)->save('Église de test', 'contact@example.org', '1 rue de l’Exemple, 44000 Nantes');
        $crawler = $client->request('GET', '/fr');
        self::assertSame('/fr/confidentialite', $crawler->selectLink('Politique de confidentialité')->attr('href'));
        self::assertStringNotContainsString('à personne', $crawler->filter('main, body')->first()->text(), 'Les données Google vont aux prestataires cités dans la politique.');
        self::assertCount(1, $crawler->filter('a[href="/fr/confidentialite#google"]'));

        // The demo journey: six steps, the real texts, screenshots present.
        self::assertCount(6, $crawler->filter('#journey .g-steps li'));
        self::assertSame('#rejoindre', $crawler->selectLink('Recevoir les messages du planning')->attr('href'));
        $steps = Given::array(json_decode(Given::found($crawler->filter('#journey')->attr('data-demo-steps-value')), true));
        $actions = array_merge(...array_map(Given::array(...), array_column($steps, 'actions')));
        $texts = implode(' ', array_map(Given::string(...), array_column($actions, 'text')));
        self::assertStringContainsString('Petit rappel : tu es au planning du samedi 16 janv. pour sonorisation.', $texts);
        self::assertStringNotContainsString('..', $texts);
        foreach ($actions as $action) {
            if (null !== Values::at($action, 'image')) {
                // One screenshot per interface language.
                foreach (array_keys(\App\Language\Languages::NAMES) as $language) {
                    self::assertFileExists(__DIR__.'/../../public/images/demo/'.$language.'/'.Values::string($action, 'image').'.webp');
                }
            }
        }
        self::assertStringNotContainsString('bénévole', $crawler->filter('body')->text());

        $client->request('GET', '/fr/planning');
        self::assertResponseRedirects('/fr/connexion', null, 'Se connecter demande le mot de passe.');
    }

    public function testTheMenuLeadsBackToThePublicPage(): void
    {
        $client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $crawler = $client->request('GET', '/fr/personnes');
        self::assertSame('/fr', $crawler->filter('#public-page-link')->attr('href'));
        // The "germ" logo at the top left; no longer in the menu.
        self::assertCount(1, $crawler->filter('.c-header__logo a#public-page-link'));
        self::assertCount(0, $crawler->filter('#main-menu a[href="/fr"]'));
    }

    public function testTheCoordinatorsNameLeadsToTheirRecord(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($em);
        $person = new \App\Entity\Person('Camille');
        $person->setAdmin(true);
        $person->setEmail('camille@example.test');
        $person->setPassword(password_hash('mot de passe de camille', \PASSWORD_BCRYPT, ['cost' => 4]));
        $em->persist($person);
        $em->flush();
        $client->loginUser(\App\Security\AdminUser::of($person), 'main');

        $link = $client->request('GET', '/fr/personnes')->filter('#my-account-link');
        self::assertSame('/fr/personnes/'.$person->getId(), $link->attr('href'));
        self::assertSame('Camille', trim($link->text()));
        self::assertCount(1, $link->filter('svg'));
    }

    public function testTheFallbackAccountHasNoLink(): void
    {
        $client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $client->request('GET', '/fr/personnes');
        self::assertSelectorNotExists('#my-account-link');
        self::assertSelectorTextContains('.c-secondary-nav', 'admin');
    }
}
