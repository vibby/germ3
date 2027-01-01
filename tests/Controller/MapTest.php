<?php

namespace App\Tests\Controller;

use App\Entity\Department;
use App\Entity\Person;
use App\Security\AdminUser;
use App\Support\Values;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeGeocoder;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Postal address, GPS coordinates and people map. */
final class MapTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FakeGeocoder $geocoder;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->geocoder = static::getContainer()->get(FakeGeocoder::class);
    }

    private function record(string $name = 'ZOÉ'): Person
    {
        $person = new Person($name);
        $person->identify(mb_convert_case($person->getName(), \MB_CASE_TITLE), 'Test');
        $this->em->persist($person);
        $this->em->flush();

        return $person;
    }

    /**
     * @param array<mixed> $fields
     */
    private function save(Person $person, array $fields): void
    {
        $crawler = $this->client->request('GET', '/fr/personnes/'.$person->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), $fields);
    }

    private function reread(Person $person): Person
    {
        $this->em->clear();

        return Given::found($this->em->find(Person::class, $person->getId()));
    }

    public function testTheAddressGivesTheCoordinates(): void
    {
        $zoe = $this->record();
        $this->save($zoe, ['street' => ' 2  place Royale ', 'postcode' => '44000', 'town' => 'Nantes']);
        self::assertResponseRedirects('/fr/personnes');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flashes, main', 'Coordonnées GPS trouvées');

        $zoe = $this->reread($zoe);
        self::assertSame(['2 place Royale', '44000', 'Nantes'], [$zoe->getStreet(), $zoe->getPostcode(), $zoe->getTown()]);
        self::assertSame('2 place Royale, 44000 Nantes', $zoe->getAddress());
        self::assertSame([47.214, -1.559], [$zoe->getLatitude(), $zoe->getLongitude()]);
        // Only the address goes to the geocoder, never the name.
        self::assertSame(['2 place Royale, 44000 Nantes'], $this->geocoder->requests);

        // Saving again without changing the address asks for nothing again.
        $this->save($zoe, []);
        self::assertCount(1, $this->geocoder->requests);
        self::assertSame(47.214, $this->reread($zoe)->getLatitude());

        // A new address asks for the coordinates again.
        $this->save($zoe, ['street' => '1 rue du Jardin']);
        self::assertSame([47.2196, -1.5426], [$this->reread($zoe)->getLatitude(), $this->reread($zoe)->getLongitude()]);

        // Without an address, no more coordinates.
        $this->save($zoe, ['street' => '', 'postcode' => '', 'town' => '']);
        $zoe = $this->reread($zoe);
        self::assertNull($zoe->getAddress());
        self::assertFalse($zoe->hasCoordinates());
    }

    public function testTypedCoordinatesWin(): void
    {
        $zoe = $this->record();
        $this->save($zoe, ['street' => '2 place Royale', 'postcode' => '44000', 'town' => 'Nantes', 'latitude' => '47,2', 'longitude' => '-1.5']);
        self::assertSame([47.2, -1.5], [$this->reread($zoe)->getLatitude(), $this->reread($zoe)->getLongitude()]);
        self::assertSame([], $this->geocoder->requests);

        // Corrected later, they stay, even if the address does not change.
        $this->save($zoe, ['latitude' => '47.25', 'longitude' => '-1.6']);
        self::assertSame([47.25, -1.6], [$this->reread($zoe)->getLatitude(), $this->reread($zoe)->getLongitude()]);

        // Emptying them (address unchanged) asks the geocoder for them again.
        $this->save($zoe, ['latitude' => '', 'longitude' => '']);
        self::assertSame([47.214, -1.559], [$this->reread($zoe)->getLatitude(), $this->reread($zoe)->getLongitude()]);
    }

    public function testInvalidCoordinatesAreRefused(): void
    {
        $zoe = $this->record();
        foreach ([['latitude' => '47.2', 'longitude' => ''], ['latitude' => 'nord', 'longitude' => '-1.5'], ['latitude' => '91', 'longitude' => '0'], ['street' => '2 place Royale'], ['postcode' => '44 000 !', 'town' => 'Nantes']] as $fields) {
            $this->save($zoe, $fields);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('.g-alerte, [role="alert"]');
        }
        self::assertFalse($this->reread($zoe)->hasCoordinates());
    }

    public function testAnAddressNotFoundOrAServiceOutage(): void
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

        // The map points out the address without a position.
        $this->client->request('GET', '/fr/personnes?view=map');
        self::assertSelectorTextContains('section[aria-labelledby="without-position"]', 'Zoé');
    }

    public function testTheMapShowsThePlacedPeople(): void
    {
        $zoe = $this->record();
        $zoe->setAddress('2 place Royale', '44000', 'Nantes');
        $zoe->locate(47.214, -1.559);
        $this->record('NOAH');
        $this->em->flush();

        $crawler = $this->client->request('GET', '/fr/personnes?view=map');
        self::assertResponseIsSuccessful();
        // A view of the People page, no longer a menu entry.
        self::assertSelectorTextContains('#views [aria-current="page"]', 'Carte');
        self::assertSelectorTextNotContains('#main-menu', 'Carte');
        self::assertSelectorExists('#filters input[name="view"][value="map"]');
        $points = json_decode(Given::found($crawler->filter('[data-controller="map"]')->attr('data-map-points-value')), true);
        self::assertSame([['id' => $zoe->getId(), 'name' => 'Zoé Test', 'address' => '2 place Royale, 44000 Nantes', 'roles' => [], 'lat' => 47.214, 'lon' => -1.559, 'record' => '/fr/personnes/'.$zoe->getId()]], $points);
        self::assertStringContainsString('img-src \'self\' data: https://tile.openstreetmap.org', Given::found($this->client->getResponse()->headers->get('Content-Security-Policy')));
        self::assertStringContainsString('frame-ancestors \'none\'', Given::found($this->client->getResponse()->headers->get('Content-Security-Policy')));
        self::assertSelectorTextContains('#map-without-address', '1 personne n’a pas d’adresse postale');
        // From the record, a link shows the person on the map.
        $this->client->request('GET', '/fr/personnes/'.$zoe->getId());
        self::assertSelectorExists('#gps a[href="/fr/personnes?view=map&person='.$zoe->getId().'"]');
        // The old address leads to the same map.
        $this->client->request('GET', '/fr/carte?person='.$zoe->getId());
        self::assertResponseRedirects('/fr/personnes?view=map&person='.$zoe->getId(), 301);
    }

    public function testTheMapFollowsThePageFilters(): void
    {
        $soundDuty = Given::found($this->em->getRepository(\App\Entity\Role::class)->findOneBy(['label' => 'Sonorisation']));
        $zoe = $this->record();
        $zoe->locate(47.214, -1.559);
        $zoe->setRoles([$soundDuty]);
        $noah = $this->record('NOAH');
        $noah->locate(47.22, -1.55);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/fr/personnes?view=map&role='.$soundDuty->getId());
        $points = json_decode(Given::found($crawler->filter('[data-controller="map"]')->attr('data-map-points-value')), true);
        self::assertSame(['Zoé Test'], array_column(Given::array($points), 'name'));
        // Switching to the list keeps the filter.
        self::assertSelectorExists('#views a[href="/fr/personnes?role='.$soundDuty->getId().'"]');
        $crawler = $this->client->request('GET', '/fr/personnes?view=map&name=noah');
        self::assertSame(['Noah Test'], array_column(Given::array(json_decode(Given::found($crawler->filter('[data-controller="map"]')->attr('data-map-points-value')), true)), 'name'));
    }

    public function testTheChurchIsOnTheMap(): void
    {
        $zoe = $this->record();
        $zoe->locate(47.22, -1.55);
        $this->em->flush();
        $this->client->request('GET', '/fr/personnes?view=map');
        self::assertSelectorExists('#map-without-church a[href="/fr/parametres#privacy"]');

        // The Settings address starts with the association's name: only the lines with numbers find the church.
        static::getContainer()->get(\App\Privacy\ContactDetails::class)->save('Association', 'contact@example.org', "Association de démonstration\n2 place Royale\n44000 Nantes");
        $crawler = $this->client->request('GET', '/fr/personnes?view=map');
        $church = json_decode(Given::found($crawler->filter('[data-controller="map"]')->attr('data-map-church-value')), true);
        self::assertSame([47.214, -1.559], [Values::at($church, 'lat'), Values::at($church, 'lon')]);
        self::assertSelectorTextContains('#map-church', '2 place Royale');
        // Found once: kept as long as the address does not change.
        $requests = \count($this->geocoder->requests);
        $this->client->request('GET', '/fr/personnes?view=map');
        self::assertCount($requests, $this->geocoder->requests);
        self::assertSelectorExists('#map-church');
    }

    public function testTheAddressOnTheSettingsPageAndAtAccountCreation(): void
    {
        $zoe = $this->record();
        // A personal link, like the one sent in reply to a message.
        $now = new \DateTimeImmutable();
        $this->em->persist(new \App\Entity\PersonalLink($zoe, hash('sha256', 'jeton-de-test-adresse'), $now, $now->modify('+1 day')));
        $this->em->flush();
        $token = '/fr/mon-compte/jeton-de-test-adresse';
        $crawler = $this->client->request('GET', $token);
        self::assertSelectorExists('#address input[name="street"][autocomplete="address-line1"]');
        $form = $crawler->selectButton('Enregistrer mes choix')->form();
        Given::choice($form, 'channel')->select('email');
        $this->client->submit($form, ['street' => '2 place Royale', 'postcode' => '44000', 'town' => 'Nantes']);
        $zoe = $this->reread($zoe);
        self::assertSame('2 place Royale, 44000 Nantes', $zoe->getAddress());
        self::assertTrue($zoe->hasCoordinates());

        $this->client->submit($this->client->request('GET', $token)->selectButton('Enregistrer mes choix')->form(), ['street' => '1 rue du Jardin', 'postcode' => '', 'town' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"], .g-alerte', 'indique aussi le code postal et la commune');
    }

    public function testTheAddressWhenCreatingACoordinatorAccount(): void
    {
        static::getContainer()->get(\App\Security\Invitations::class)->invite('zoe@example.org', null, 'Marc');
        $link = null;
        foreach (Given::emails(self::getMailerMessages()) as $message) {
            preg_match('#/fr/invitation/[A-Za-z0-9_-]{20,}#', Given::string($message->getTextBody()), $found) && $link = $found[0];
        }
        $this->client->request('GET', '/fr/deconnexion');
        $crawler = $this->client->request('GET', (string) $link);
        self::assertSelectorExists('#address input[name="postcode"]');
        $this->client->submit($crawler->selectButton('Créer mon compte')->form([
            'first_name' => 'Zoé', 'last_name' => 'Test', 'password' => 'un mot de passe assez long', 'confirmation' => 'un mot de passe assez long',
            'street' => '1 rue du Jardin', 'postcode' => '44000', 'town' => 'Nantes',
        ]));
        self::assertResponseRedirects();
        $zoe = Given::found($this->em->getRepository(Person::class)->findOneBy(['email' => 'zoe@example.org']));
        $this->em->refresh($zoe);
        self::assertSame('1 rue du Jardin, 44000 Nantes', $zoe->getAddress());
        self::assertSame([47.2196, -1.5426], [$zoe->getLatitude(), $zoe->getLongitude()]);
    }

    public function testTheMapIsEmptyWithoutCoordinates(): void
    {
        $this->record();
        $this->client->request('GET', '/fr/personnes?view=map');
        self::assertSelectorExists('#map-empty');
    }

    public function testADepartmentCoordinatorDoesNotSeeTheMap(): void
    {
        $sound = new Department('Son');
        $this->em->persist($sound);
        $pauline = new Person('PAULINE');
        $pauline->identify(mb_convert_case($pauline->getName(), \MB_CASE_TITLE), 'Test');
        $pauline->setAdmin(true);
        $pauline->setEmail('pauline@example.org');
        $pauline->setPassword('empreinte-de-test');
        $pauline->setDepartment($sound);
        $this->em->persist($pauline);
        $this->em->flush();
        $this->client->loginUser(AdminUser::of($pauline), 'main');

        $this->client->request('GET', '/fr/personnes?view=map');
        self::assertResponseStatusCodeSame(403);
    }
}
