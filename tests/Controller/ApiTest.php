<?php

namespace App\Tests\Controller;

use App\Demo\DemoData;
use App\Entity\ApiToken;
use App\Entity\Person;
use App\Security\AdminUser;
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
        static::getContainer()->get(DemoData::class)->load(false);
        // Les deux responsables de la démo, avec un mot de passe (sans quoi ils ne sont plus responsables).
        foreach ([DemoData::SUPER_ADMIN, DemoData::DEPARTMENT_ADMIN] as $email) {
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
        $this->client->loginUser(AdminUser::of($this->personne($email)), 'main');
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
        $jeton = $this->jeton(DemoData::SUPER_ADMIN);
        // Seule l'empreinte est gardée.
        self::assertNull($this->em->getRepository(\App\Entity\ApiToken::class)->findOneBy(['fingerprint' => $jeton]));
        self::assertSame(substr($jeton, -4), $this->em->getRepository(\App\Entity\ApiToken::class)->findOneBy([])->getEnding());

        self::assertSame(['id' => $this->personne(DemoData::SUPER_ADMIN)->getId(), 'full_name' => 'Alex Bertin', 'super_admin' => true, 'department' => null], $this->lire('/me', $jeton)['data']);

        $trimestres = $this->lire('/quarters', $jeton)['data'];
        self::assertCount(1, $trimestres);
        self::assertFalse($trimestres[0]['linked_to_google_sheet']);
        $planning = $this->lire('/schedule', $jeton)['data'];
        self::assertSame($trimestres[0]['id'], $planning['quarter']['id']);
        self::assertGreaterThan(20, \count($planning['assignments']));
        $premiere = $planning['assignments'][0];
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $premiere['date']);
        self::assertContains($premiere['status'], ['planned', 'confirmed', 'refused']);
        self::assertArrayNotHasKey('telephone', $premiere['person'] ?? []);
        // Filtres du planning.
        $jour = $premiere['date'];
        foreach ($this->lire('/schedule?from='.$jour.'&to='.$jour, $jeton)['data']['assignments'] as $a) {
            self::assertSame($jour, $a['date']);
        }
        self::assertSame(400, $this->lire('/schedule?from=demain', $jeton)['error']['code']);

        self::assertCount($this->em->getRepository(\App\Entity\Duty::class)->count([]), $this->lire('/duties', $jeton)['data']);
        self::assertNotEmpty($this->lire('/roles', $jeton)['data']);
        self::assertNotEmpty($this->lire('/events', $jeton)['data']);
        self::assertCount(3, $this->lire('/venues', $jeton)['data']);
        self::assertSame(['Musique', 'Son et vidéo'], array_column($this->lire('/departments', $jeton)['data'], 'name'));

        // Les personnes : sans coordonnées, sauf demandées.
        $reponse = $this->lire('/people', $jeton);
        self::assertSame(['page' => 1, 'per_page' => 50, 'total' => 15, 'pages' => 1], $reponse['pagination']);
        self::assertArrayNotHasKey('contact', $reponse['data'][0]);
        self::assertArrayNotHasKey('adresse', $reponse['data'][0]);
        $claire = $this->lire('/people?name=morel&fields=contact,address', $jeton)['data'];
        self::assertCount(1, $claire);
        self::assertSame(['Claire', 'Morel', 'claire@example.org', 'Nantes'], [$claire[0]['first_name'], $claire[0]['last_name'], $claire[0]['contact']['email'], $claire[0]['address']['town']]);
        self::assertSame('Son et vidéo', $claire[0]['department']['name']);
        self::assertSame($claire[0]['id'], $this->lire('/people/'.$claire[0]['id'], $jeton)['data']['id']);
        self::assertSame(400, $this->lire('/people?fields=religion', $jeton)['error']['code']);
        self::assertSame(404, $this->lire('/people/999999', $jeton)['error']['code']);
        self::assertSame(404, $this->lire('/inconnu', $jeton)['error']['code']);
        // The former French addresses answer 410 and name the English one.
        $ancienne = $this->lire('/personnes/12?champs=contact', $jeton)['error'];
        self::assertSame(410, $ancienne['code']);
        self::assertStringContainsString('/api/v1/people/12', $ancienne['message']);
        self::assertStringContainsString('/api/v1/schedule/assignments/3/status', $this->lire('/planning/affectations/3/statut', $jeton)['error']['message']);

        // L'usage est noté sur la page des jetons.
        $this->client->loginUser(AdminUser::of($this->personne(DemoData::SUPER_ADMIN)), 'main');
        $this->client->request('GET', '/jetons-api');
        self::assertSelectorTextContains('[data-jeton]', 'utilisé le');
    }

    public function testUnResponsableDeDepartementNeLitQueSesPostes(): void
    {
        // Un poste hors de son département.
        $evenement = $this->em->getRepository(\App\Entity\Event::class)->findOneBy([]);
        $this->em->persist(new \App\Entity\Duty($evenement, 'accueil', 'Accueil', 'ACCUEIL'));
        $this->em->flush();
        $jeton = $this->jeton(DemoData::DEPARTMENT_ADMIN);
        $moi = $this->lire('/me', $jeton)['data'];
        self::assertFalse($moi['super_admin']);
        self::assertSame('Son et vidéo', $moi['department']['name']);

        $postes = $this->lire('/duties', $jeton)['data'];
        $cles = array_column($postes, 'key');
        sort($cles);
        self::assertSame(['diaporama', 'sonorisation', 'video'], $cles);
        $sesPostes = array_column($postes, 'id');
        foreach ($this->lire('/schedule', $jeton)['data']['assignments'] as $a) {
            self::assertContains($a['duty_id'], $sesPostes);
        }
        $musique = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'accueil']);
        self::assertSame(403, $this->lire('/duties/'.$musique->getId(), $jeton)['error']['code']);
        self::assertSame([], $this->lire('/schedule?duty='.$musique->getId(), $jeton)['data']['assignments']);
        self::assertSame(403, $this->lire('/people', $jeton)['error']['code']);
        // Ses services à elle.
        foreach ($this->lire('/me/services', $jeton)['data'] as $service) {
            self::assertSame($moi['id'], $service['person']['id']);
            self::assertNotSame('refused', $service['status']);
        }
    }

    public function testSansJetonValableRienNeSort(): void
    {
        self::assertSame(401, $this->lire('/schedule', null)['error']['code']);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        self::assertSame(401, $this->lire('/schedule', 'germ_inventé')['error']['code']);
        $this->client->request('GET', '/api/v1/me', server: ['HTTP_AUTHORIZATION' => 'Basic YWRtaW46Z2VybQ==']);
        self::assertResponseStatusCodeSame(401);

        $jeton = $this->jeton(DemoData::SUPER_ADMIN);
        // Pas d'écriture sur une adresse de lecture.
        $this->client->request('POST', '/api/v1/people', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$jeton]);
        self::assertResponseStatusCodeSame(405);
        // Pas de cookie de session.
        self::assertSame([], $this->client->getResponse()->headers->getCookies());

        // Déclassé, son jeton ne sert plus.
        $alex = $this->personne(DemoData::SUPER_ADMIN);
        $alex->setPassword(null);
        $this->em->flush();
        self::assertStringContainsString('no longer a coordinator', $this->lire('/me', $jeton)['error']['message']);
        $alex = $this->personne(DemoData::SUPER_ADMIN);
        $alex->setPassword('empreinte-de-test');
        $this->em->flush();
        $reponse = $this->lire('/me', $jeton);
        self::assertResponseIsSuccessful(json_encode($reponse));

        // Expiré.
        $this->em->clear();
        $enBase = $this->em->getRepository(\App\Entity\ApiToken::class)->findOneBy([]);
        (new \ReflectionProperty(\App\Entity\ApiToken::class, 'expiresAt'))->setValue($enBase, new \DateTimeImmutable('-1 minute'));
        $this->em->flush();
        self::assertStringContainsString('expired', $this->lire('/me', $jeton)['error']['message']);

        // Révoqué.
        $nouveau = $this->jeton(DemoData::SUPER_ADMIN, 'Deuxième');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->lire('/me', $nouveau);
        self::assertResponseIsSuccessful();
        $this->client->loginUser(AdminUser::of($this->personne(DemoData::SUPER_ADMIN)), 'main');
        $crawler = $this->client->request('GET', '/jetons-api');
        $this->client->submit($crawler->filter('[data-jeton]')->eq(0)->selectButton('Révoquer')->form());
        self::assertResponseRedirects('/jetons-api');
        $this->client->getCookieJar()->clear();
        self::assertSame(401, $this->lire('/me', $nouveau)['error']['code']);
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
        $this->client->loginUser(AdminUser::of($this->personne(DemoData::DEPARTMENT_ADMIN)), 'main');
        $crawler = $this->client->request('GET', '/jetons-api');
        $this->client->submit($crawler->selectButton('Créer le jeton')->form(['nom' => ' ']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'Donnez un nom au jeton');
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
