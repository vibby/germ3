<?php

namespace App\Tests\Controller;

use App\Demo\DonneesDeDemo;
use App\Entity\ApiToken;
use App\Entity\Person;
use App\Security\Responsable;
use App\Tests\Support\BaseVide;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** L'API v1 en lecture seule, et les jetons qui l'ouvrent. */
final class ApiTest extends WebTestCase
{
    use BaseVide;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        static::getContainer()->get('cache.rate_limiter')->clear();
        static::getContainer()->get(DonneesDeDemo::class)->charger(false);
        // Les deux responsables de la démo, avec un mot de passe (sans quoi ils ne sont plus responsables).
        foreach ([DonneesDeDemo::SUPER_ADMIN, DonneesDeDemo::RESPONSABLE] as $email) {
            $this->personne($email)->setPassword('empreinte-de-test');
        }
        $this->em->flush();
    }

    private function personne(string $email): \App\Entity\Person
    {
        return $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['email' => $email]);
    }

    /** Crée un jeton depuis la page des jetons, connecté comme cette personne, et le rend. */
    private function jeton(string $email, string $nom = 'Script de test'): string
    {
        $this->client->loginUser(Responsable::de($this->personne($email)), 'main');
        $crawler = $this->client->request('GET', '/jetons-api');
        self::assertResponseIsSuccessful();
        $crawler = $this->client->submit($crawler->selectButton('Créer le jeton')->form(['nom' => $nom, 'duree' => '30']));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $jeton = $crawler->filter('#nouveau-jeton code')->text();
        self::assertStringStartsWith('germ_', $jeton);
        $this->client->getCookieJar()->clear();

        return $jeton;
    }

    private function lire(string $adresse, ?string $jeton): array
    {
        $this->client->request('GET', '/api/v1'.$adresse, server: null === $jeton ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$jeton]);
        self::assertSame('application/json', $this->client->getResponse()->headers->get('Content-Type'));

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    public function testUnSuperAdminLitTout(): void
    {
        $jeton = $this->jeton(DonneesDeDemo::SUPER_ADMIN);
        // Seule l'empreinte est gardée.
        self::assertNull($this->em->getRepository(\App\Entity\ApiToken::class)->findOneBy(['fingerprint' => $jeton]));
        self::assertSame(substr($jeton, -4), $this->em->getRepository(\App\Entity\ApiToken::class)->findOneBy([])->getEnding());

        self::assertSame(['id' => $this->personne(DonneesDeDemo::SUPER_ADMIN)->getId(), 'nom_complet' => 'Alex Bertin', 'super_admin' => true, 'departement' => null], $this->lire('/moi', $jeton)['donnees']);

        $trimestres = $this->lire('/trimestres', $jeton)['donnees'];
        self::assertCount(1, $trimestres);
        self::assertFalse($trimestres[0]['relie_au_google_sheet']);
        $planning = $this->lire('/planning', $jeton)['donnees'];
        self::assertSame($trimestres[0]['id'], $planning['trimestre']['id']);
        self::assertGreaterThan(20, \count($planning['affectations']));
        $premiere = $planning['affectations'][0];
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $premiere['date']);
        self::assertContains($premiere['statut'], ['planifie', 'confirme', 'refuse']);
        self::assertArrayNotHasKey('telephone', $premiere['personne'] ?? []);
        // Filtres du planning.
        $jour = $premiere['date'];
        foreach ($this->lire('/planning?depuis='.$jour.'&jusqua='.$jour, $jeton)['donnees']['affectations'] as $a) {
            self::assertSame($jour, $a['date']);
        }
        self::assertSame(400, $this->lire('/planning?depuis=demain', $jeton)['erreur']['code']);

        self::assertCount($this->em->getRepository(\App\Entity\Duty::class)->count([]), $this->lire('/postes', $jeton)['donnees']);
        self::assertNotEmpty($this->lire('/roles', $jeton)['donnees']);
        self::assertNotEmpty($this->lire('/evenements', $jeton)['donnees']);
        self::assertCount(3, $this->lire('/lieux', $jeton)['donnees']);
        self::assertSame(['Musique', 'Son et vidéo'], array_column($this->lire('/departements', $jeton)['donnees'], 'nom'));

        // Les personnes : sans coordonnées, sauf demandées.
        $reponse = $this->lire('/personnes', $jeton);
        self::assertSame(['page' => 1, 'par_page' => 50, 'total' => 15, 'pages' => 1], $reponse['pagination']);
        self::assertArrayNotHasKey('contact', $reponse['donnees'][0]);
        self::assertArrayNotHasKey('adresse', $reponse['donnees'][0]);
        $claire = $this->lire('/personnes?nom=morel&champs=contact,adresse', $jeton)['donnees'];
        self::assertCount(1, $claire);
        self::assertSame(['Claire', 'Morel', 'claire@example.org', 'Nantes'], [$claire[0]['prenom'], $claire[0]['nom_de_famille'], $claire[0]['contact']['email'], $claire[0]['adresse']['commune']]);
        self::assertSame('Son et vidéo', $claire[0]['departement']['nom']);
        self::assertSame($claire[0]['id'], $this->lire('/personnes/'.$claire[0]['id'], $jeton)['donnees']['id']);
        self::assertSame(400, $this->lire('/personnes?champs=religion', $jeton)['erreur']['code']);
        self::assertSame(404, $this->lire('/personnes/999999', $jeton)['erreur']['code']);
        self::assertSame(404, $this->lire('/inconnu', $jeton)['erreur']['code']);

        // L'usage est noté sur la page des jetons.
        $this->client->loginUser(Responsable::de($this->personne(DonneesDeDemo::SUPER_ADMIN)), 'main');
        $this->client->request('GET', '/jetons-api');
        self::assertSelectorTextContains('[data-jeton]', 'utilisé le');
    }

    public function testUnResponsableDeDepartementNeLitQueSesPostes(): void
    {
        // Un poste hors de son département.
        $evenement = $this->em->getRepository(\App\Entity\Event::class)->findOneBy([]);
        $this->em->persist(new \App\Entity\Duty($evenement, 'accueil', 'Accueil', 'ACCUEIL'));
        $this->em->flush();
        $jeton = $this->jeton(DonneesDeDemo::RESPONSABLE);
        $moi = $this->lire('/moi', $jeton)['donnees'];
        self::assertFalse($moi['super_admin']);
        self::assertSame('Son et vidéo', $moi['departement']['nom']);

        $postes = $this->lire('/postes', $jeton)['donnees'];
        $cles = array_column($postes, 'cle');
        sort($cles);
        self::assertSame(['diaporama', 'sonorisation', 'video'], $cles);
        $sesPostes = array_column($postes, 'id');
        foreach ($this->lire('/planning', $jeton)['donnees']['affectations'] as $a) {
            self::assertContains($a['poste_id'], $sesPostes);
        }
        $musique = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'accueil']);
        self::assertSame(403, $this->lire('/postes/'.$musique->getId(), $jeton)['erreur']['code']);
        self::assertSame([], $this->lire('/planning?poste='.$musique->getId(), $jeton)['donnees']['affectations']);
        self::assertSame(403, $this->lire('/personnes', $jeton)['erreur']['code']);
        // Ses services à elle.
        foreach ($this->lire('/moi/services', $jeton)['donnees'] as $service) {
            self::assertSame($moi['id'], $service['personne']['id']);
            self::assertNotSame('refuse', $service['statut']);
        }
    }

    public function testSansJetonValableRienNeSort(): void
    {
        self::assertSame(401, $this->lire('/planning', null)['erreur']['code']);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        self::assertSame(401, $this->lire('/planning', 'germ_inventé')['erreur']['code']);
        $this->client->request('GET', '/api/v1/moi', server: ['HTTP_AUTHORIZATION' => 'Basic YWRtaW46Z2VybQ==']);
        self::assertResponseStatusCodeSame(401);

        $jeton = $this->jeton(DonneesDeDemo::SUPER_ADMIN);
        // Pas d'écriture sur une adresse de lecture.
        $this->client->request('POST', '/api/v1/personnes', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$jeton]);
        self::assertResponseStatusCodeSame(405);
        // Pas de cookie de session.
        self::assertSame([], $this->client->getResponse()->headers->getCookies());

        // Déclassé, son jeton ne sert plus.
        $alex = $this->personne(DonneesDeDemo::SUPER_ADMIN);
        $alex->setPassword(null);
        $this->em->flush();
        self::assertStringContainsString('plus responsable', $this->lire('/moi', $jeton)['erreur']['message']);
        $alex = $this->personne(DonneesDeDemo::SUPER_ADMIN);
        $alex->setPassword('empreinte-de-test');
        $this->em->flush();
        $reponse = $this->lire('/moi', $jeton);
        self::assertResponseIsSuccessful(json_encode($reponse));

        // Expiré.
        $this->em->clear();
        $enBase = $this->em->getRepository(\App\Entity\ApiToken::class)->findOneBy([]);
        (new \ReflectionProperty(\App\Entity\ApiToken::class, 'expiresAt'))->setValue($enBase, new \DateTimeImmutable('-1 minute'));
        $this->em->flush();
        self::assertStringContainsString('expiré', $this->lire('/moi', $jeton)['erreur']['message']);

        // Révoqué.
        $nouveau = $this->jeton(DonneesDeDemo::SUPER_ADMIN, 'Deuxième');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->lire('/moi', $nouveau);
        self::assertResponseIsSuccessful();
        $this->client->loginUser(Responsable::de($this->personne(DonneesDeDemo::SUPER_ADMIN)), 'main');
        $crawler = $this->client->request('GET', '/jetons-api');
        $this->client->submit($crawler->filter('[data-jeton]')->eq(0)->selectButton('Révoquer')->form());
        self::assertResponseRedirects('/jetons-api');
        $this->client->getCookieJar()->clear();
        self::assertSame(401, $this->lire('/moi', $nouveau)['erreur']['code']);
    }

    public function testLaDocumentationEstPublique(): void
    {
        $doc = $this->lire('/doc', null);
        self::assertResponseIsSuccessful();
        self::assertSame('3.1.0', $doc['openapi']);
        self::assertSame('http://localhost/api/v1', $doc['servers'][0]['url']);
        // Chaque route de l'API est documentée.
        $routes = array_filter(iterator_to_array(static::getContainer()->get('router')->getRouteCollection()), fn ($r) => str_starts_with($r->getPath(), '/api/v1'));
        foreach ($routes as $route) {
            $chemin = substr($route->getPath(), \strlen('/api/v1'));
            self::assertArrayHasKey($chemin, $doc['paths'], $route->getPath());
            foreach ($route->getMethods() as $methode) {
                self::assertArrayHasKey(strtolower($methode), $doc['paths'][$chemin], $methode.' '.$route->getPath());
            }
        }
    }

    public function testUnJetonSansNomEstRefuse(): void
    {
        $this->client->loginUser(Responsable::de($this->personne(DonneesDeDemo::RESPONSABLE)), 'main');
        $crawler = $this->client->request('GET', '/jetons-api');
        $this->client->submit($crawler->selectButton('Créer le jeton')->form(['nom' => ' ']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-erreur', 'Donnez un nom au jeton');
        self::assertSame(0, $this->em->getRepository(\App\Entity\ApiToken::class)->count([]));

        // Un jeton en écriture, si la case est cochée.
        $crawler = $this->client->submit($crawler->selectButton('Créer le jeton')->form(['nom' => 'Outil', 'ecriture' => true]));
        self::assertResponseIsSuccessful();
        self::assertTrue($this->em->getRepository(\App\Entity\ApiToken::class)->findOneBy([])->canWrite());
        self::assertSelectorTextContains('[data-jeton]', 'lecture et écriture');
        // Son lien de compte mène à ses jetons.
        self::assertSelectorExists('#lien-mon-compte[href="/jetons-api"]');
    }
}
