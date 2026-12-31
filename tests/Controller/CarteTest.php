<?php

namespace App\Tests\Controller;

use App\Entity\Department;
use App\Entity\Person;
use App\Security\Responsable;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxGeocodeur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Adresse postale, coordonnées GPS et carte des personnes. */
final class CarteTest extends WebTestCase
{
    use BaseVide;
    use Connexion;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FauxGeocodeur $geocodeur;

    protected function setUp(): void
    {
        $this->client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        $this->geocodeur = static::getContainer()->get(FauxGeocodeur::class);
    }

    private function fiche(string $nom = 'ZOÉ'): \App\Entity\Person
    {
        $personne = new \App\Entity\Person($nom);
        $personne->identify(mb_convert_case($personne->getName(), \MB_CASE_TITLE), 'Test');
        $this->em->persist($personne);
        $this->em->flush();

        return $personne;
    }

    private function enregistrer(\App\Entity\Person $personne, array $champs): void
    {
        $crawler = $this->client->request('GET', '/personnes/'.$personne->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), $champs);
    }

    private function relire(\App\Entity\Person $personne): \App\Entity\Person
    {
        $this->em->clear();

        return $this->em->find(\App\Entity\Person::class, $personne->getId());
    }

    public function testLAdresseDonneLesCoordonnees(): void
    {
        $zoe = $this->fiche();
        $this->enregistrer($zoe, ['rue' => ' 2  place Royale ', 'code_postal' => '44000', 'commune' => 'Nantes']);
        self::assertResponseRedirects('/personnes');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flashes, main', 'Coordonnées GPS trouvées');

        $zoe = $this->relire($zoe);
        self::assertSame(['2 place Royale', '44000', 'Nantes'], [$zoe->getStreet(), $zoe->getPostcode(), $zoe->getTown()]);
        self::assertSame('2 place Royale, 44000 Nantes', $zoe->getAddress());
        self::assertSame([47.214, -1.559], [$zoe->getLatitude(), $zoe->getLongitude()]);
        // Seule l'adresse part au géocodeur, jamais le nom.
        self::assertSame(['2 place Royale, 44000 Nantes'], $this->geocodeur->demandes);

        // Réenregistrer sans changer l'adresse ne redemande rien.
        $this->enregistrer($zoe, []);
        self::assertCount(1, $this->geocodeur->demandes);
        self::assertSame(47.214, $this->relire($zoe)->getLatitude());

        // Une nouvelle adresse redemande les coordonnées.
        $this->enregistrer($zoe, ['rue' => '1 rue du Jardin']);
        self::assertSame([47.2196, -1.5426], [$this->relire($zoe)->getLatitude(), $this->relire($zoe)->getLongitude()]);

        // Sans adresse, plus de coordonnées.
        $this->enregistrer($zoe, ['rue' => '', 'code_postal' => '', 'commune' => '']);
        $zoe = $this->relire($zoe);
        self::assertNull($zoe->getAddress());
        self::assertFalse($zoe->hasCoordinates());
    }

    public function testDesCoordonneesSaisiesLEmportent(): void
    {
        $zoe = $this->fiche();
        $this->enregistrer($zoe, ['rue' => '2 place Royale', 'code_postal' => '44000', 'commune' => 'Nantes', 'latitude' => '47,2', 'longitude' => '-1.5']);
        self::assertSame([47.2, -1.5], [$this->relire($zoe)->getLatitude(), $this->relire($zoe)->getLongitude()]);
        self::assertSame([], $this->geocodeur->demandes);

        // Corrigées plus tard, elles restent, même si l'adresse ne change pas.
        $this->enregistrer($zoe, ['latitude' => '47.25', 'longitude' => '-1.6']);
        self::assertSame([47.25, -1.6], [$this->relire($zoe)->getLatitude(), $this->relire($zoe)->getLongitude()]);

        // Les vider (adresse inchangée) les redemande au géocodeur.
        $this->enregistrer($zoe, ['latitude' => '', 'longitude' => '']);
        self::assertSame([47.214, -1.559], [$this->relire($zoe)->getLatitude(), $this->relire($zoe)->getLongitude()]);
    }

    public function testDesCoordonneesInvalidesSontRefusees(): void
    {
        $zoe = $this->fiche();
        foreach ([['latitude' => '47.2', 'longitude' => ''], ['latitude' => 'nord', 'longitude' => '-1.5'], ['latitude' => '91', 'longitude' => '0'], ['rue' => '2 place Royale'], ['code_postal' => '44 000 !', 'commune' => 'Nantes']] as $champs) {
            $this->enregistrer($zoe, $champs);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('.g-alerte, [role="alert"]');
        }
        self::assertFalse($this->relire($zoe)->hasCoordinates());
    }

    public function testUneAdresseIntrouvableOuUnServiceEnPanne(): void
    {
        $zoe = $this->fiche();
        $this->enregistrer($zoe, ['rue' => 'Rue inventée', 'code_postal' => '44999', 'commune' => 'Nulle-part']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Cette adresse n’a pas été trouvée');
        $zoe = $this->relire($zoe);
        self::assertSame('Rue inventée, 44999 Nulle-part', $zoe->getAddress());
        self::assertFalse($zoe->hasCoordinates());

        $this->geocodeur->enPanne = true;
        $this->enregistrer($zoe, ['rue' => '2 place Royale', 'code_postal' => '44000', 'commune' => 'Nantes']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'ne répond pas');
        self::assertSame('2 place Royale, 44000 Nantes', $this->relire($zoe)->getAddress());

        // La carte signale l'adresse sans position.
        $this->client->request('GET', '/personnes?vue=carte');
        self::assertSelectorTextContains('section[aria-labelledby="sans-position"]', 'Zoé');
    }

    public function testLaCarteMontreLesPersonnesPlacees(): void
    {
        $zoe = $this->fiche();
        $zoe->setAddress('2 place Royale', '44000', 'Nantes');
        $zoe->locate(47.214, -1.559);
        $this->fiche('NOAH');
        $this->em->flush();

        $crawler = $this->client->request('GET', '/personnes?vue=carte');
        self::assertResponseIsSuccessful();
        // Une présentation de la page Personnes, plus une entrée du menu.
        self::assertSelectorTextContains('#vues [aria-current="page"]', 'Carte');
        self::assertSelectorTextNotContains('#menu-principal', 'Carte');
        self::assertSelectorExists('#filtres input[name="vue"][value="carte"]');
        $points = json_decode($crawler->filter('[data-controller="carte"]')->attr('data-carte-points-value'), true);
        self::assertSame([['id' => $zoe->getId(), 'nom' => 'Zoé Test', 'adresse' => '2 place Royale, 44000 Nantes', 'roles' => [], 'lat' => 47.214, 'lon' => -1.559, 'fiche' => '/personnes/'.$zoe->getId()]], $points);
        self::assertStringContainsString('img-src \'self\' data: https://tile.openstreetmap.org', $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertStringContainsString('frame-ancestors \'none\'', $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertSelectorTextContains('#carte-sans-adresse', '1 personne n’a pas d’adresse postale');
        // Depuis la fiche, un lien montre la personne sur la carte.
        $this->client->request('GET', '/personnes/'.$zoe->getId());
        self::assertSelectorExists('#gps a[href="/personnes?vue=carte&personne='.$zoe->getId().'"]');
        // L'ancienne adresse mène à la même carte.
        $this->client->request('GET', '/carte?personne='.$zoe->getId());
        self::assertResponseRedirects('/personnes?vue=carte&personne='.$zoe->getId(), 301);
    }

    public function testLaCarteSuitLesFiltresDeLaPage(): void
    {
        $sono = $this->em->getRepository(\App\Entity\Role::class)->findOneBy(['label' => 'Sonorisation']);
        $zoe = $this->fiche();
        $zoe->locate(47.214, -1.559);
        $zoe->setRoles([$sono]);
        $noah = $this->fiche('NOAH');
        $noah->locate(47.22, -1.55);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/personnes?vue=carte&role='.$sono->getId());
        $points = json_decode($crawler->filter('[data-controller="carte"]')->attr('data-carte-points-value'), true);
        self::assertSame(['Zoé Test'], array_column($points, 'nom'));
        // Passer à la liste garde le filtre.
        self::assertSelectorExists('#vues a[href="/personnes?role='.$sono->getId().'"]');
        $crawler = $this->client->request('GET', '/personnes?vue=carte&nom=noah');
        self::assertSame(['Noah Test'], array_column(json_decode($crawler->filter('[data-controller="carte"]')->attr('data-carte-points-value'), true), 'nom'));
    }

    public function testLEgliseEstSurLaCarte(): void
    {
        $zoe = $this->fiche();
        $zoe->locate(47.22, -1.55);
        $this->em->flush();
        $this->client->request('GET', '/personnes?vue=carte');
        self::assertSelectorExists('#carte-sans-eglise a[href="/parametres#confidentialite"]');

        // L'adresse des Paramètres commence par le nom de l'association : seules les lignes chiffrées trouvent l'église.
        static::getContainer()->get(\App\Confidentialite\Coordonnees::class)->enregistrer('Association', 'contact@example.org', "Association de démonstration\n2 place Royale\n44000 Nantes");
        $crawler = $this->client->request('GET', '/personnes?vue=carte');
        $eglise = json_decode($crawler->filter('[data-controller="carte"]')->attr('data-carte-eglise-value'), true);
        self::assertSame([47.214, -1.559], [$eglise['lat'], $eglise['lon']]);
        self::assertSelectorTextContains('#carte-eglise', '2 place Royale');
        // Trouvée une fois : gardée tant que l'adresse ne change pas.
        $demandes = \count($this->geocodeur->demandes);
        $this->client->request('GET', '/personnes?vue=carte');
        self::assertCount($demandes, $this->geocodeur->demandes);
        self::assertSelectorExists('#carte-eglise');
    }

    public function testLAdresseSurLaPageDesReglagesEtALaCreationDuCompte(): void
    {
        $zoe = $this->fiche();
        // Un lien personnel, comme celui envoyé en réponse à un message.
        $maintenant = new \DateTimeImmutable();
        $this->em->persist(new \App\Entity\PersonalLink($zoe, hash('sha256', 'jeton-de-test-adresse'), $maintenant, $maintenant->modify('+1 day')));
        $this->em->flush();
        $jeton = '/mon-compte/jeton-de-test-adresse';
        $crawler = $this->client->request('GET', $jeton);
        self::assertSelectorExists('#adresse input[name="rue"][autocomplete="address-line1"]');
        $formulaire = $crawler->selectButton('Enregistrer mes choix')->form();
        $formulaire['canal']->select('email');
        $this->client->submit($formulaire, ['rue' => '2 place Royale', 'code_postal' => '44000', 'commune' => 'Nantes']);
        $zoe = $this->relire($zoe);
        self::assertSame('2 place Royale, 44000 Nantes', $zoe->getAddress());
        self::assertTrue($zoe->hasCoordinates());

        $this->client->submit($this->client->request('GET', $jeton)->selectButton('Enregistrer mes choix')->form(), ['rue' => '1 rue du Jardin', 'code_postal' => '', 'commune' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"], .g-alerte', 'indique aussi le code postal et la commune');
    }

    public function testLAdresseALaCreationDUnCompteDeResponsable(): void
    {
        static::getContainer()->get(\App\Security\Invitations::class)->inviter('zoe@example.org', null, 'Marc');
        $lien = null;
        foreach (self::getMailerMessages() as $message) {
            preg_match('#/invitation/[A-Za-z0-9_-]{20,}#', $message->getTextBody(), $trouve) && $lien = $trouve[0];
        }
        $this->client->request('GET', '/deconnexion');
        $crawler = $this->client->request('GET', $lien);
        self::assertSelectorExists('#adresse input[name="code_postal"]');
        $this->client->submit($crawler->selectButton('Créer mon compte')->form([
            'prenom' => 'Zoé', 'nom_de_famille' => 'Test', 'mot_de_passe' => 'un mot de passe assez long', 'confirmation' => 'un mot de passe assez long',
            'rue' => '1 rue du Jardin', 'code_postal' => '44000', 'commune' => 'Nantes',
        ]));
        self::assertResponseRedirects();
        $zoe = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['email' => 'zoe@example.org']);
        $this->em->refresh($zoe);
        self::assertSame('1 rue du Jardin, 44000 Nantes', $zoe->getAddress());
        self::assertSame([47.2196, -1.5426], [$zoe->getLatitude(), $zoe->getLongitude()]);
    }

    public function testLaCarteEstVideSansCoordonnees(): void
    {
        $this->fiche();
        $this->client->request('GET', '/personnes?vue=carte');
        self::assertSelectorExists('#carte-vide');
    }

    public function testUnResponsableDeDepartementNeVoitPasLaCarte(): void
    {
        $son = new \App\Entity\Department('Son');
        $this->em->persist($son);
        $pauline = new \App\Entity\Person('PAULINE');
        $pauline->identify(mb_convert_case($pauline->getName(), \MB_CASE_TITLE), 'Test');
        $pauline->setAdmin(true);
        $pauline->setEmail('pauline@example.org');
        $pauline->setPassword('empreinte-de-test');
        $pauline->setDepartment($son);
        $this->em->persist($pauline);
        $this->em->flush();
        $this->client->loginUser(Responsable::de($pauline), 'main');

        $this->client->request('GET', '/personnes?vue=carte');
        self::assertResponseStatusCodeSame(403);
    }
}
