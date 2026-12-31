<?php

namespace App\Tests\Controller;

use App\Confidentialite\Coordonnees;
use App\Tests\Support\BaseVide;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PresentationTest extends WebTestCase
{
    use BaseVide;
    use \App\Tests\Support\Connexion;

    public function testPagePubliqueAvecConnexionEtConfidentialite(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $client->disableReboot();
        $this->viderLaBase(static::getContainer()->get(EntityManagerInterface::class));

        $crawler = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'planning des services de l’église');
        self::assertSelectorNotExists('.c-primary-nav');
        self::assertSelectorTextNotContains('footer', 'Édité par');
        self::assertSame('fENy5ixuH9TStwlHBMDsdhe_dX6Te4TlXfd0Qw4JA6Q', $crawler->filter('head meta[name="google-site-verification"]')->attr('content'));
        self::assertSame('/planning', $crawler->selectLink('Admin')->attr('href'));
        self::assertCount(1, $crawler->filter('a[href="/planning"]'), 'Un seul lien vers l’administration.');
        self::assertCount(0, $crawler->selectLink('Politique de confidentialité'), 'Pas de lien vers une page encore vide.');

        static::getContainer()->get(Coordonnees::class)->enregistrer('Église de test', 'contact@example.org', '1 rue de l’Exemple, 44000 Nantes');
        $crawler = $client->request('GET', '/');
        self::assertSame('/confidentialite', $crawler->selectLink('Politique de confidentialité')->attr('href'));
        self::assertStringNotContainsString('à personne', $crawler->filter('main, body')->first()->text(), 'Les données Google vont aux prestataires cités dans la politique.');
        self::assertCount(1, $crawler->filter('a[href="/confidentialite#google"]'));

        // Le parcours de démonstration : six étapes, les vrais textes, des captures présentes.
        self::assertCount(6, $crawler->filter('#parcours .g-etapes li'));
        self::assertSame('#rejoindre', $crawler->selectLink('Recevoir les messages du planning')->attr('href'));
        $etapes = json_decode($crawler->filter('#parcours')->attr('data-demo-etapes-value'), true);
        $textes = implode(' ', array_column(array_merge(...array_column($etapes, 'actions')), 'texte'));
        self::assertStringContainsString('Petit rappel : tu es au planning du samedi 16 janv. pour sonorisation.', $textes);
        self::assertStringNotContainsString('..', $textes);
        foreach (array_merge(...array_column($etapes, 'actions')) as $action) {
            if (isset($action['image'])) {
                // Une capture par langue de l'interface.
                foreach (array_keys(\App\Langue\Langues::NOMS) as $langue) {
                    self::assertFileExists(__DIR__.'/../../public/images/demo/'.$langue.'/'.$action['image'].'.webp');
                }
            }
        }
        self::assertStringNotContainsString('bénévole', $crawler->filter('body')->text());

        $client->request('GET', '/planning');
        self::assertResponseRedirects('/connexion', null, 'Se connecter demande le mot de passe.');
    }

    public function testLeMenuRameneALaPagePublique(): void
    {
        $client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $crawler = $client->request('GET', '/personnes');
        self::assertSame('/', $crawler->filter('#lien-page-publique')->attr('href'));
        // Le logo « germ » en haut à gauche ; plus dans le menu.
        self::assertCount(1, $crawler->filter('.c-header__logo a#lien-page-publique'));
        self::assertCount(0, $crawler->filter('#menu-principal a[href="/"]'));
    }

    public function testLeNomDuResponsableMeneASaFiche(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $em = static::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);
        $this->viderLaBase($em);
        $personne = new \App\Entity\Personne('Camille');
        $personne->setAdmin(true);
        $personne->setEmail('camille@example.test');
        $personne->definirMotDePasse(password_hash('mot de passe de camille', \PASSWORD_BCRYPT, ['cost' => 4]));
        $em->persist($personne);
        $em->flush();
        $client->loginUser(\App\Security\Responsable::de($personne), 'main');

        $lien = $client->request('GET', '/personnes')->filter('#lien-mon-compte');
        self::assertSame('/personnes/'.$personne->getId(), $lien->attr('href'));
        self::assertSame('Camille', trim($lien->text()));
        self::assertCount(1, $lien->filter('svg'));
    }

    public function testLeCompteDeSecoursNAPasDeLien(): void
    {
        $client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $client->request('GET', '/personnes');
        self::assertSelectorNotExists('#lien-mon-compte');
        self::assertSelectorTextContains('.c-secondary-nav', 'admin');
    }
}
