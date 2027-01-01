<?php

namespace App\Tests\Controller;

use App\Entity\Department;
use App\Entity\Person;
use App\Security\AdminUser;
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
    private FauxGeocodeur $geocoder;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->geocoder = static::getContainer()->get(FauxGeocodeur::class);
    }

    private function record(string $name = 'ZOÉ'): \App\Entity\Person
    {
        $person = new \App\Entity\Person($name);
        $person->identify(mb_convert_case($person->getName(), \MB_CASE_TITLE), 'Test');
        $this->em->persist($person);
        $this->em->flush();

        return $person;
    }

    private function save(\App\Entity\Person $person, array $fields): void
    {
        $crawler = $this->client->request('GET', '/personnes/'.$person->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), $fields);
    }

    private function reread(\App\Entity\Person $person): \App\Entity\Person
    {
        $this->em->clear();

        return $this->em->find(\App\Entity\Person::class, $person->getId());
    }

    public function testLAdresseDonneLesCoordonnees(): void
    {
        $zoe = $this->record();
        $this->save($zoe, ['street' => ' 2  place Royale ', 'postcode' => '44000', 'town' => 'Nantes']);
        self::assertResponseRedirects('/personnes');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flashes, main', 'Coordonnées GPS trouvées');

        $zoe = $this->reread($zoe);
        self::assertSame(['2 place Royale', '44000', 'Nantes'], [$zoe->getStreet(), $zoe->getPostcode(), $zoe->getTown()]);
        self::assertSame('2 place Royale, 44000 Nantes', $zoe->getAddress());
        self::assertSame([47.214, -1.559], [$zoe->getLatitude(), $zoe->getLongitude()]);
        // Seule l'adresse part au géocodeur, jamais le nom.
        self::assertSame(['2 place Royale, 44000 Nantes'], $this->geocoder->requests);

        // Réenregistrer sans changer l'adresse ne redemande rien.
        $this->save($zoe, []);
        self::assertCount(1, $this->geocoder->requests);
        self::assertSame(47.214, $this->reread($zoe)->getLatitude());

        // Une nouvelle adresse redemande les coordonnées.
        $this->save($zoe, ['street' => '1 rue du Jardin']);
        self::assertSame([47.2196, -1.5426], [$this->reread($zoe)->getLatitude(), $this->reread($zoe)->getLongitude()]);

        // Sans adresse, plus de coordonnées.
        $this->save($zoe, ['street' => '', 'postcode' => '', 'town' => '']);
        $zoe = $this->reread($zoe);
        self::assertNull($zoe->getAddress());
        self::assertFalse($zoe->hasCoordinates());
    }

    public function testDesCoordonneesSaisiesLEmportent(): void
    {
        $zoe = $this->record();
        $this->save($zoe, ['street' => '2 place Royale', 'postcode' => '44000', 'town' => 'Nantes', 'latitude' => '47,2', 'longitude' => '-1.5']);
        self::assertSame([47.2, -1.5], [$this->reread($zoe)->getLatitude(), $this->reread($zoe)->getLongitude()]);
        self::assertSame([], $this->geocoder->requests);

        // Corrigées plus tard, elles restent, même si l'adresse ne change pas.
        $this->save($zoe, ['latitude' => '47.25', 'longitude' => '-1.6']);
        self::assertSame([47.25, -1.6], [$this->reread($zoe)->getLatitude(), $this->reread($zoe)->getLongitude()]);

        // Les vider (adresse inchangée) les redemande au géocodeur.
        $this->save($zoe, ['latitude' => '', 'longitude' => '']);
        self::assertSame([47.214, -1.559], [$this->reread($zoe)->getLatitude(), $this->reread($zoe)->getLongitude()]);
    }

    public function testDesCoordonneesInvalidesSontRefusees(): void
    {
        $zoe = $this->record();
        foreach ([['latitude' => '47.2', 'longitude' => ''], ['latitude' => 'nord', 'longitude' => '-1.5'], ['latitude' => '91', 'longitude' => '0'], ['street' => '2 place Royale'], ['postcode' => '44 000 !', 'town' => 'Nantes']] as $fields) {
            $this->save($zoe, $fields);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('.g-alerte, [role="alert"]');
        }
        self::assertFalse($this->reread($zoe)->hasCoordinates());
    }

    public function testUneAdresseIntrouvableOuUnServiceEnPanne(): void
    {
        $zoe = $this->record();
        $this->save($zoe, ['street' => 'Rue inventée', 'postcode' => '44999', 'town' => 'Nulle-part']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Cette adresse n’a pas été trouvée');
        $zoe = $this->reread($zoe);
        self::assertSame('Rue inventée, 44999 Nulle-part', $zoe->getAddress());
        self::assertFalse($zoe->hasCoordinates());

        $this->geocoder->broken = true;
        $this->save($zoe, ['street' => '2 place Royale', 'postcode' => '44000', 'town' => 'Nantes']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'ne répond pas');
        self::assertSame('2 place Royale, 44000 Nantes', $this->reread($zoe)->getAddress());

        // La carte signale l'adresse sans position.
        $this->client->request('GET', '/personnes?view=map');
        self::assertSelectorTextContains('section[aria-labelledby="sans-position"]', 'Zoé');
    }

    public function testLaCarteMontreLesPersonnesPlacees(): void
    {
        $zoe = $this->record();
        $zoe->setAddress('2 place Royale', '44000', 'Nantes');
        $zoe->locate(47.214, -1.559);
        $this->record('NOAH');
        $this->em->flush();

        $crawler = $this->client->request('GET', '/personnes?view=map');
        self::assertResponseIsSuccessful();
        // Une présentation de la page Personnes, plus une entrée du menu.
        self::assertSelectorTextContains('#vues [aria-current="page"]', 'Carte');
        self::assertSelectorTextNotContains('#menu-principal', 'Carte');
        self::assertSelectorExists('#filtres input[name="view"][value="map"]');
        $points = json_decode($crawler->filter('[data-controller="map"]')->attr('data-map-points-value'), true);
        self::assertSame([['id' => $zoe->getId(), 'name' => 'Zoé Test', 'address' => '2 place Royale, 44000 Nantes', 'roles' => [], 'lat' => 47.214, 'lon' => -1.559, 'record' => '/personnes/'.$zoe->getId()]], $points);
        self::assertStringContainsString('img-src \'self\' data: https://tile.openstreetmap.org', $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertStringContainsString('frame-ancestors \'none\'', $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertSelectorTextContains('#carte-sans-adresse', '1 personne n’a pas d’adresse postale');
        // Depuis la fiche, un lien montre la personne sur la carte.
        $this->client->request('GET', '/personnes/'.$zoe->getId());
        self::assertSelectorExists('#gps a[href="/personnes?view=map&person='.$zoe->getId().'"]');
        // L'ancienne adresse mène à la même carte.
        $this->client->request('GET', '/carte?person='.$zoe->getId());
        self::assertResponseRedirects('/personnes?view=map&person='.$zoe->getId(), 301);
    }

    public function testLaCarteSuitLesFiltresDeLaPage(): void
    {
        $soundDuty = $this->em->getRepository(\App\Entity\Role::class)->findOneBy(['label' => 'Sonorisation']);
        $zoe = $this->record();
        $zoe->locate(47.214, -1.559);
        $zoe->setRoles([$soundDuty]);
        $noah = $this->record('NOAH');
        $noah->locate(47.22, -1.55);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/personnes?view=map&role='.$soundDuty->getId());
        $points = json_decode($crawler->filter('[data-controller="map"]')->attr('data-map-points-value'), true);
        self::assertSame(['Zoé Test'], array_column($points, 'name'));
        // Passer à la liste garde le filtre.
        self::assertSelectorExists('#vues a[href="/personnes?role='.$soundDuty->getId().'"]');
        $crawler = $this->client->request('GET', '/personnes?view=map&name=noah');
        self::assertSame(['Noah Test'], array_column(json_decode($crawler->filter('[data-controller="map"]')->attr('data-map-points-value'), true), 'name'));
    }

    public function testLEgliseEstSurLaCarte(): void
    {
        $zoe = $this->record();
        $zoe->locate(47.22, -1.55);
        $this->em->flush();
        $this->client->request('GET', '/personnes?view=map');
        self::assertSelectorExists('#carte-sans-eglise a[href="/parametres#confidentialite"]');

        // L'adresse des Paramètres commence par le nom de l'association : seules les lignes chiffrées trouvent l'église.
        static::getContainer()->get(\App\Privacy\ContactDetails::class)->save('Association', 'contact@example.org', "Association de démonstration\n2 place Royale\n44000 Nantes");
        $crawler = $this->client->request('GET', '/personnes?view=map');
        $church = json_decode($crawler->filter('[data-controller="map"]')->attr('data-map-church-value'), true);
        self::assertSame([47.214, -1.559], [$church['lat'], $church['lon']]);
        self::assertSelectorTextContains('#carte-eglise', '2 place Royale');
        // Trouvée une fois : gardée tant que l'adresse ne change pas.
        $requests = \count($this->geocoder->requests);
        $this->client->request('GET', '/personnes?view=map');
        self::assertCount($requests, $this->geocoder->requests);
        self::assertSelectorExists('#carte-eglise');
    }

    public function testLAdresseSurLaPageDesReglagesEtALaCreationDuCompte(): void
    {
        $zoe = $this->record();
        // Un lien personnel, comme celui envoyé en réponse à un message.
        $now = new \DateTimeImmutable();
        $this->em->persist(new \App\Entity\PersonalLink($zoe, hash('sha256', 'jeton-de-test-adresse'), $now, $now->modify('+1 day')));
        $this->em->flush();
        $token = '/mon-compte/jeton-de-test-adresse';
        $crawler = $this->client->request('GET', $token);
        self::assertSelectorExists('#adresse input[name="street"][autocomplete="address-line1"]');
        $form = $crawler->selectButton('Enregistrer mes choix')->form();
        $form['channel']->select('email');
        $this->client->submit($form, ['street' => '2 place Royale', 'postcode' => '44000', 'town' => 'Nantes']);
        $zoe = $this->reread($zoe);
        self::assertSame('2 place Royale, 44000 Nantes', $zoe->getAddress());
        self::assertTrue($zoe->hasCoordinates());

        $this->client->submit($this->client->request('GET', $token)->selectButton('Enregistrer mes choix')->form(), ['street' => '1 rue du Jardin', 'postcode' => '', 'town' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"], .g-alerte', 'indique aussi le code postal et la commune');
    }

    public function testLAdresseALaCreationDUnCompteDeResponsable(): void
    {
        static::getContainer()->get(\App\Security\Invitations::class)->invite('zoe@example.org', null, 'Marc');
        $link = null;
        foreach (self::getMailerMessages() as $message) {
            preg_match('#/invitation/[A-Za-z0-9_-]{20,}#', $message->getTextBody(), $found) && $link = $found[0];
        }
        $this->client->request('GET', '/deconnexion');
        $crawler = $this->client->request('GET', $link);
        self::assertSelectorExists('#adresse input[name="postcode"]');
        $this->client->submit($crawler->selectButton('Créer mon compte')->form([
            'first_name' => 'Zoé', 'last_name' => 'Test', 'password' => 'un mot de passe assez long', 'confirmation' => 'un mot de passe assez long',
            'street' => '1 rue du Jardin', 'postcode' => '44000', 'town' => 'Nantes',
        ]));
        self::assertResponseRedirects();
        $zoe = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['email' => 'zoe@example.org']);
        $this->em->refresh($zoe);
        self::assertSame('1 rue du Jardin, 44000 Nantes', $zoe->getAddress());
        self::assertSame([47.2196, -1.5426], [$zoe->getLatitude(), $zoe->getLongitude()]);
    }

    public function testLaCarteEstVideSansCoordonnees(): void
    {
        $this->record();
        $this->client->request('GET', '/personnes?view=map');
        self::assertSelectorExists('#carte-vide');
    }

    public function testUnResponsableDeDepartementNeVoitPasLaCarte(): void
    {
        $sound = new \App\Entity\Department('Son');
        $this->em->persist($sound);
        $pauline = new \App\Entity\Person('PAULINE');
        $pauline->identify(mb_convert_case($pauline->getName(), \MB_CASE_TITLE), 'Test');
        $pauline->setAdmin(true);
        $pauline->setEmail('pauline@example.org');
        $pauline->setPassword('empreinte-de-test');
        $pauline->setDepartment($sound);
        $this->em->persist($pauline);
        $this->em->flush();
        $this->client->loginUser(AdminUser::of($pauline), 'main');

        $this->client->request('GET', '/personnes?view=map');
        self::assertResponseStatusCodeSame(403);
    }
}
