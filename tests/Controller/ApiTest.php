<?php

namespace App\Tests\Controller;

use App\Demo\DemoData;
use App\Entity\ApiToken;
use App\Entity\Person;
use App\Security\AdminUser;
use App\Support\Values;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Given;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** The read-only v1 API, and the tokens that open it. */
final class ApiTest extends WebTestCase
{
    use EmptyDatabase;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        static::getContainer()->get('cache.rate_limiter')->clear();
        static::getContainer()->get(DemoData::class)->load(false);
        // The demo's two coordinators, with a password (otherwise they are no longer coordinators).
        foreach ([DemoData::SUPER_ADMIN, DemoData::DEPARTMENT_ADMIN] as $email) {
            $this->person($email)->setPassword('empreinte-de-test');
        }
        $this->em->flush();
    }

    private function person(string $email): Person
    {
        return Given::found($this->em->getRepository(Person::class)->findOneBy(['email' => $email]));
    }

    /** Creates a token from the tokens page, logged in as this person, and returns it. */
    private function token(string $email, string $name = 'Script de test'): string
    {
        $this->client->loginUser(AdminUser::of($this->person($email)), 'main');
        $crawler = $this->client->request('GET', '/fr/jetons-api');
        self::assertResponseIsSuccessful();
        $crawler = $this->client->submit($crawler->selectButton('Créer le jeton')->form(['name' => $name, 'duration' => '30']));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $token = $crawler->filter('#new-token code')->text();
        self::assertStringStartsWith('germ_', $token);
        $this->client->getCookieJar()->clear();

        return $token;
    }

    /**
     * @return array<mixed>
     */
    private function read(string $address, ?string $token): array
    {
        $this->client->request('GET', '/api/v1'.$address, server: null === $token ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertSame('application/json', $this->client->getResponse()->headers->get('Content-Type'));

        return Given::array(json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testASuperAdminReadsEverything(): void
    {
        $token = $this->token(DemoData::SUPER_ADMIN);
        // Only the fingerprint is kept.
        self::assertNull($this->em->getRepository(ApiToken::class)->findOneBy(['fingerprint' => $token]));
        self::assertSame(substr($token, -4), Given::found($this->em->getRepository(ApiToken::class)->findOneBy([]))->getEnding());

        self::assertSame(['id' => $this->person(DemoData::SUPER_ADMIN)->getId(), 'full_name' => 'Alex Bertin', 'super_admin' => true, 'department' => null], $this->read('/me', $token)['data']);

        $quarters = $this->read('/quarters', $token)['data'];
        self::assertCount(1, Given::array($quarters));
        self::assertFalse(Values::at($quarters, 0, 'linked_to_google_sheet'));
        $schedule = $this->read('/schedule', $token)['data'];
        self::assertSame(Values::at($quarters, 0, 'id'), Values::at($schedule, 'quarter', 'id'));
        self::assertGreaterThan(20, \count(Given::array(Values::at($schedule, 'assignments'))));
        $firstOne = Values::at($schedule, 'assignments', 0);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', Given::string(Values::at($firstOne, 'date')));
        self::assertContains(Values::at($firstOne, 'status'), ['planned', 'confirmed', 'refused']);
        self::assertArrayNotHasKey('telephone', Given::array(Values::at($firstOne, 'person') ?? []));
        // Schedule filters.
        $day = Values::string($firstOne, 'date');
        foreach (Given::array(Values::at($this->read('/schedule?from='.$day.'&to='.$day, $token), 'data', 'assignments')) as $a) {
            self::assertSame($day, Values::at($a, 'date'));
        }
        self::assertSame(400, Values::at($this->read('/schedule?from=demain', $token), 'error', 'code'));

        self::assertCount($this->em->getRepository(\App\Entity\Duty::class)->count([]), Given::array($this->read('/duties', $token)['data']));
        self::assertNotEmpty($this->read('/roles', $token)['data']);
        self::assertNotEmpty($this->read('/events', $token)['data']);
        self::assertCount(3, Given::array($this->read('/venues', $token)['data']));
        self::assertSame(['Musique', 'Son et vidéo'], array_column(Given::array($this->read('/departments', $token)['data']), 'name'));

        // People: without contact details, unless asked for.
        $response = $this->read('/people', $token);
        self::assertSame(['page' => 1, 'per_page' => 50, 'total' => 15, 'pages' => 1], $response['pagination']);
        self::assertArrayNotHasKey('contact', Given::array(Values::at($response, 'data', 0)));
        self::assertArrayNotHasKey('adresse', Given::array(Values::at($response, 'data', 0)));
        $claire = $this->read('/people?name=morel&fields=contact,address', $token)['data'];
        self::assertCount(1, Given::array($claire));
        self::assertSame(['Claire', 'Morel', 'claire@example.org', 'Nantes'], [Values::at($claire, 0, 'first_name'), Values::at($claire, 0, 'last_name'), Values::at($claire, 0, 'contact', 'email'), Values::at($claire, 0, 'address', 'town')]);
        self::assertSame('Son et vidéo', Values::at($claire, 0, 'department', 'name'));
        self::assertSame(Values::at($claire, 0, 'id'), Values::at($this->read('/people/'.Given::int(Values::at($claire, 0, 'id')), $token), 'data', 'id'));
        self::assertSame(400, Values::at($this->read('/people?fields=religion', $token), 'error', 'code'));
        self::assertSame(404, Values::at($this->read('/people/999999', $token), 'error', 'code'));
        self::assertSame(404, Values::at($this->read('/inconnu', $token), 'error', 'code'));
        // The former French addresses answer 410 and name the English one.
        $former = $this->read('/personnes/12?champs=contact', $token)['error'];
        self::assertSame(410, Values::at($former, 'code'));
        self::assertStringContainsString('/api/v1/people/12', Given::string(Values::at($former, 'message')));
        self::assertStringContainsString('/api/v1/schedule/assignments/3/status', Given::string(Values::at($this->read('/planning/affectations/3/statut', $token), 'error', 'message')));

        // Usage is noted on the tokens page.
        $this->client->loginUser(AdminUser::of($this->person(DemoData::SUPER_ADMIN)), 'main');
        $this->client->request('GET', '/fr/jetons-api');
        self::assertSelectorTextContains('[data-token]', 'utilisé le');
    }

    public function testADepartmentCoordinatorOnlyReadsTheirDuties(): void
    {
        // A duty outside their department.
        $event = Given::found($this->em->getRepository(\App\Entity\Event::class)->findOneBy([]));
        $this->em->persist(new \App\Entity\Duty($event, 'accueil', 'Accueil', 'ACCUEIL'));
        $this->em->flush();
        $token = $this->token(DemoData::DEPARTMENT_ADMIN);
        $me = $this->read('/me', $token)['data'];
        self::assertFalse(Values::at($me, 'super_admin'));
        self::assertSame('Son et vidéo', Values::at($me, 'department', 'name'));

        $duties = $this->read('/duties', $token)['data'];
        $keys = array_column(Given::array($duties), 'key');
        sort($keys);
        self::assertSame(['diaporama', 'sonorisation', 'video'], $keys);
        $theirDuties = array_column(Given::array($duties), 'id');
        foreach (Given::array(Values::at($this->read('/schedule', $token), 'data', 'assignments')) as $a) {
            self::assertContains(Values::at($a, 'duty_id'), $theirDuties);
        }
        $music = Given::found($this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'accueil']));
        self::assertSame(403, Values::at($this->read('/duties/'.$music->getId(), $token), 'error', 'code'));
        self::assertSame([], Values::at($this->read('/schedule?duty='.$music->getId(), $token), 'data', 'assignments'));
        self::assertSame(403, Values::at($this->read('/people', $token), 'error', 'code'));
        // Her own services.
        foreach (Given::array($this->read('/me/services', $token)['data']) as $service) {
            self::assertSame(Values::at($me, 'id'), Values::at($service, 'person', 'id'));
            self::assertNotSame('refused', Values::at($service, 'status'));
        }
    }

    public function testWithoutAValidTokenNothingComesOut(): void
    {
        self::assertSame(401, Values::at($this->read('/schedule', null), 'error', 'code'));
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        self::assertSame(401, Values::at($this->read('/schedule', 'germ_inventé'), 'error', 'code'));
        $this->client->request('GET', '/api/v1/me', server: ['HTTP_AUTHORIZATION' => 'Basic YWRtaW46Z2VybQ==']);
        self::assertResponseStatusCodeSame(401);

        $token = $this->token(DemoData::SUPER_ADMIN);
        // No writing on a read address.
        $this->client->request('POST', '/api/v1/people', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame(405);
        // No session cookie.
        self::assertSame([], $this->client->getResponse()->headers->getCookies());

        // Demoted, their token no longer works.
        $alex = $this->person(DemoData::SUPER_ADMIN);
        $alex->setPassword(null);
        $this->em->flush();
        self::assertStringContainsString('no longer a coordinator', Given::string(Values::at($this->read('/me', $token), 'error', 'message')));
        $alex = $this->person(DemoData::SUPER_ADMIN);
        $alex->setPassword('empreinte-de-test');
        $this->em->flush();
        $response = $this->read('/me', $token);
        self::assertResponseIsSuccessful(json_encode($response, \JSON_THROW_ON_ERROR));

        // Expired.
        $this->em->clear();
        $inDatabase = $this->em->getRepository(ApiToken::class)->findOneBy([]);
        (new \ReflectionProperty(ApiToken::class, 'expiresAt'))->setValue($inDatabase, new \DateTimeImmutable('-1 minute'));
        $this->em->flush();
        self::assertStringContainsString('expired', Given::string(Values::at($this->read('/me', $token), 'error', 'message')));

        // Revoked.
        $new = $this->token(DemoData::SUPER_ADMIN, 'Deuxième');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->read('/me', $new);
        self::assertResponseIsSuccessful();
        $this->client->loginUser(AdminUser::of($this->person(DemoData::SUPER_ADMIN)), 'main');
        $crawler = $this->client->request('GET', '/fr/jetons-api');
        $this->client->submit($crawler->filter('[data-token]')->eq(0)->selectButton('Révoquer')->form());
        self::assertResponseRedirects('/fr/jetons-api');
        $this->client->getCookieJar()->clear();
        self::assertSame(401, Values::at($this->read('/me', $new), 'error', 'code'));
    }

    public function testTheDocumentationIsPublic(): void
    {
        $doc = $this->read('/doc', null);
        self::assertResponseIsSuccessful();
        self::assertSame('3.1.0', $doc['openapi']);
        self::assertSame('http://localhost/api/v1', Values::at($doc, 'servers', 0, 'url'));
        // Every API route is documented.
        $routes = array_filter(iterator_to_array(static::getContainer()->get('router')->getRouteCollection()), fn ($r) => str_starts_with($r->getPath(), '/api/v1'));
        foreach ($routes as $route) {
            $path = substr($route->getPath(), \strlen('/api/v1'));
            self::assertArrayHasKey($path, Given::array($doc['paths']), $route->getPath());
            foreach ($route->getMethods() as $method) {
                self::assertArrayHasKey(strtolower($method), Given::array(Values::at($doc, 'paths', $path)), $method.' '.$route->getPath());
            }
        }
    }

    public function testATokenWithoutANameIsRefused(): void
    {
        $this->client->loginUser(AdminUser::of($this->person(DemoData::DEPARTMENT_ADMIN)), 'main');
        $crawler = $this->client->request('GET', '/fr/jetons-api');
        $this->client->submit($crawler->selectButton('Créer le jeton')->form(['name' => ' ']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'Donnez un nom au jeton');
        self::assertSame(0, $this->em->getRepository(ApiToken::class)->count([]));

        // A write token, if the box is ticked.
        $crawler = $this->client->submit($crawler->selectButton('Créer le jeton')->form(['name' => 'Outil', 'write' => true]));
        self::assertResponseIsSuccessful();
        self::assertTrue(Given::found($this->em->getRepository(ApiToken::class)->findOneBy([]))->canWrite());
        self::assertSelectorTextContains('[data-token]', 'lecture et écriture');
        // Their account link leads to their tokens.
        self::assertSelectorExists('#my-account-link[href="/fr/jetons-api"]');
    }
}
