<?php

namespace App\Tests\Controller;

use App\Entity\Departement;
use App\Entity\Personne;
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
        $this->client = self::connecter(static::createClient());
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        $this->geocodeur = static::getContainer()->get(FauxGeocodeur::class);
    }

    private function fiche(string $nom = 'ZOÉ'): Personne
    {
        $personne = new Personne($nom);
        $this->em->persist($personne);
        $this->em->flush();

        return $personne;
    }

    private function enregistrer(Personne $personne, array $champs): void
    {
        $crawler = $this->client->request('GET', '/personnes/'.$personne->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), $champs);
    }

    private function relire(Personne $personne): Personne
    {
        $this->em->clear();

        return $this->em->find(Personne::class, $personne->getId());
    }

    public function testLAdresseDonneLesCoordonnees(): void
    {
        $zoe = $this->fiche();
        $this->enregistrer($zoe, ['adresse' => "2 place Royale\r\n44000 Nantes"]);
        self::assertResponseRedirects('/personnes');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flashes, main', 'Coordonnées GPS trouvées');

        $zoe = $this->relire($zoe);
        self::assertSame("2 place Royale\n44000 Nantes", $zoe->getAdresse());
        self::assertSame([47.214, -1.559], [$zoe->getLatitude(), $zoe->getLongitude()]);
        // Seule l'adresse part au géocodeur, jamais le nom.
        self::assertSame(["2 place Royale\n44000 Nantes"], $this->geocodeur->demandes);

        // Réenregistrer sans changer l'adresse ne redemande rien.
        $this->enregistrer($zoe, []);
        self::assertCount(1, $this->geocodeur->demandes);
        self::assertSame(47.214, $this->relire($zoe)->getLatitude());

        // Une nouvelle adresse redemande les coordonnées.
        $this->enregistrer($zoe, ['adresse' => '1 rue du Jardin 44000 Nantes']);
        self::assertSame([47.2196, -1.5426], [$this->relire($zoe)->getLatitude(), $this->relire($zoe)->getLongitude()]);

        // Sans adresse, plus de coordonnées.
        $this->enregistrer($zoe, ['adresse' => '']);
        $zoe = $this->relire($zoe);
        self::assertNull($zoe->getAdresse());
        self::assertFalse($zoe->aDesCoordonnees());
    }

    public function testDesCoordonneesSaisiesLEmportent(): void
    {
        $zoe = $this->fiche();
        $this->enregistrer($zoe, ['adresse' => '2 place Royale 44000 Nantes', 'latitude' => '47,2', 'longitude' => '-1.5']);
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
        foreach ([['latitude' => '47.2', 'longitude' => ''], ['latitude' => 'nord', 'longitude' => '-1.5'], ['latitude' => '91', 'longitude' => '0']] as $champs) {
            $this->enregistrer($zoe, $champs);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('.g-alerte, [role="alert"]');
        }
        self::assertFalse($this->relire($zoe)->aDesCoordonnees());
    }

    public function testUneAdresseIntrouvableOuUnServiceEnPanne(): void
    {
        $zoe = $this->fiche();
        $this->enregistrer($zoe, ['adresse' => 'Rue inventée 44999 Nulle-part']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Cette adresse n’a pas été trouvée');
        $zoe = $this->relire($zoe);
        self::assertSame('Rue inventée 44999 Nulle-part', $zoe->getAdresse());
        self::assertFalse($zoe->aDesCoordonnees());

        $this->geocodeur->enPanne = true;
        $this->enregistrer($zoe, ['adresse' => '2 place Royale 44000 Nantes']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'ne répond pas');
        self::assertSame('2 place Royale 44000 Nantes', $this->relire($zoe)->getAdresse());

        // La carte signale l'adresse sans position.
        $this->client->request('GET', '/carte');
        self::assertSelectorTextContains('section[aria-labelledby="sans-position"]', 'ZOÉ');
    }

    public function testLaCarteMontreLesPersonnesPlacees(): void
    {
        $zoe = $this->fiche();
        $zoe->setAdresse('2 place Royale 44000 Nantes');
        $zoe->placer(47.214, -1.559);
        $this->fiche('NOAH');
        $this->em->flush();

        $crawler = $this->client->request('GET', '/carte');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#menu-principal', 'Carte');
        $points = json_decode($crawler->filter('[data-controller="carte"]')->attr('data-carte-points-value'), true);
        self::assertSame([['id' => $zoe->getId(), 'nom' => 'ZOÉ', 'adresse' => '2 place Royale 44000 Nantes', 'roles' => [], 'lat' => 47.214, 'lon' => -1.559, 'fiche' => '/personnes/'.$zoe->getId()]], $points);
        self::assertStringContainsString('img-src \'self\' data: https://tile.openstreetmap.org', $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertStringContainsString('frame-ancestors \'none\'', $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertSelectorTextContains('main', '1 personne n’a pas d’adresse postale');
        // Depuis la fiche, un lien montre la personne sur la carte.
        $this->client->request('GET', '/personnes/'.$zoe->getId());
        self::assertSelectorExists('#gps a[href="/carte?personne='.$zoe->getId().'"]');
    }

    public function testLaCarteEstVideSansCoordonnees(): void
    {
        $this->fiche();
        $this->client->request('GET', '/carte');
        self::assertSelectorExists('#carte-vide');
    }

    public function testUnResponsableDeDepartementNeVoitPasLaCarte(): void
    {
        $son = new Departement('Son');
        $this->em->persist($son);
        $pauline = new Personne('PAULINE');
        $pauline->setAdmin(true);
        $pauline->setEmail('pauline@example.org');
        $pauline->definirMotDePasse('empreinte-de-test');
        $pauline->setDepartement($son);
        $this->em->persist($pauline);
        $this->em->flush();
        $this->client->loginUser(Responsable::de($pauline), 'main');

        $this->client->request('GET', '/carte');
        self::assertResponseStatusCodeSame(403);
    }
}
