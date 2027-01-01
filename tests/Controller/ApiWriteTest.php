<?php

namespace App\Tests\Controller;

use App\Demo\DemoData;
use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\SyncedCell;
use App\Entity\ReplacementRequest;
use App\Entity\ApiToken;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** The v1 API for writing: a token with the write right, same rules as the pages. */
final class ApiWriteTest extends WebTestCase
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
    }

    private function demo(): void
    {
        static::getContainer()->get(DemoData::class)->load(false);
        foreach ([DemoData::SUPER_ADMIN, DemoData::DEPARTMENT_ADMIN] as $email) {
            $this->person(['email' => $email])->setPassword('empreinte-de-test');
        }
        $this->em->flush();
    }

    private function person(array $criteria): \App\Entity\Person
    {
        return $this->em->getRepository(\App\Entity\Person::class)->findOneBy($criteria);
    }

    /** A token put directly in the database: the page that creates them is tested in ApiTest. */
    private function token(string $email, bool $writable = true): string
    {
        $token = \App\Entity\ApiToken::PREFIX.bin2hex(random_bytes(16));
        $this->em->persist(new \App\Entity\ApiToken($this->person(['email' => $email]), 'test', $token, new \DateTimeImmutable(), new \DateTimeImmutable('+1 day'), $writable));
        $this->em->flush();

        return $token;
    }

    private function send(string $method, string $address, string $token, ?array $body = null): array
    {
        $this->client->request($method, '/api/v1'.$address, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], content: null === $body ? null : json_encode($body));

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function code(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    /** A free slot of a duty, in the demo quarter: [date, duty]. */
    private function freeSlot(): array
    {
        $quarter = $this->em->getRepository(\App\Entity\Quarter::class)->findOneBy([]);
        foreach ($this->em->getRepository(\App\Entity\Duty::class)->findAll() as $duty) {
            foreach ($quarter->getSaturdays() as $saturday) {
                $date = (new \DateTimeImmutable($saturday))->modify(sprintf('+%d days', $duty->getEvent()->getDayOffset()))->format('Y-m-d');
                if (\count($this->em->getRepository(\App\Entity\Assignment::class)->findBy(['date' => new \DateTimeImmutable($date), 'duty' => $duty])) < $duty->getSlots()) {
                    return [$date, $duty];
                }
            }
        }
        self::fail('Aucune place libre dans la démo.');
    }

    public function testAReadOnlyTokenDoesNotWrite(): void
    {
        $this->demo();
        $token = $this->token(DemoData::SUPER_ADMIN, false);
        $slot = $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy([]);
        $response = $this->send('PUT', '/schedule/assignments/'.$slot->getId().'/status', $token, ['status' => 'confirmed']);
        self::assertSame(403, $this->code());
        self::assertStringContainsString('read only', $response['error']['message']);
        $this->send('PATCH', '/people/'.$slot->getPerson()?->getId(), $token, ['first_name' => 'X']);
        self::assertContains($this->code(), [403, 405]);
        // An unknown method on a read address.
        $this->send('DELETE', '/duties', $token);
        self::assertSame(405, $this->code());
    }

    public function testPlaceAPersonInAFreeSlot(): void
    {
        $this->demo();
        $token = $this->token(DemoData::SUPER_ADMIN);
        [$date, $duty] = $this->freeSlot();
        $without = $this->person(['name' => 'SACHA']); // no role
        $response = $this->send('POST', '/schedule/assignments', $token, ['date' => $date, 'duty_id' => $duty->getId(), 'person_id' => $without->getId()]);
        self::assertSame(422, $this->code());
        self::assertArrayHasKey('person_id', $response['error']['fields']);

        $who = null;
        foreach ($this->em->getRepository(\App\Entity\Person::class)->findAll() as $p) {
            if ($p->canHold($duty) && null === $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy(['date' => new \DateTimeImmutable($date), 'duty' => $duty, 'person' => $p])) {
                $who = $p;
            }
        }
        $response = $this->send('POST', '/schedule/assignments', $token, ['date' => $date, 'duty_id' => $duty->getId(), 'person_id' => $who->getId()]);
        self::assertSame(201, $this->code(), json_encode($response));
        self::assertSame([$date, $duty->getId(), $who->getId(), 'planned'], [$response['data']['date'], $response['data']['duty_id'], $response['data']['person']['id'], $response['data']['status']]);
        // A second time: already placed.
        $this->send('POST', '/schedule/assignments', $token, ['date' => $date, 'duty_id' => $duty->getId(), 'person_id' => $who->getId()]);
        self::assertSame(409, $this->code());

        // Mauvais jour, mauvaise saisie.
        $nextDay = (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        $this->send('POST', '/schedule/assignments', $token, ['date' => $nextDay, 'duty_id' => $duty->getId(), 'person_id' => $who->getId()]);
        self::assertSame(422, $this->code());
        $this->send('POST', '/schedule/assignments', $token, ['date' => '9 janvier', 'duty_id' => '3']);
        self::assertSame(422, $this->code());
        $this->client->request('POST', '/api/v1/schedule/assignments', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: '{pas du json');
        self::assertSame(400, $this->code());
    }

    public function testConfirmWithdrawAndAskForAReplacement(): void
    {
        $this->demo();
        $token = $this->token(DemoData::SUPER_ADMIN);
        $today = new \DateTimeImmutable('today');
        $slot = null;
        foreach ($this->em->getRepository(\App\Entity\Assignment::class)->findBy([], ['date' => 'ASC']) as $a) {
            if (null !== $a->getPerson() && Status::Planned === $a->getStatus() && $a->getDate() >= $today) {
                $slot = $a;
                break;
            }
        }
        $id = $slot->getId();
        self::assertSame('confirmed', $this->send('PUT', "/schedule/assignments/$id/status", $token, ['status' => 'confirmed'])['data']['status']);
        $this->send('PUT', "/schedule/assignments/$id/status", $token, ['status' => 'peut-être']);
        self::assertSame(422, $this->code());

        // A withdrawal: like the person's answer, an alert and a replacement request.
        self::assertSame('refused', $this->send('PUT', "/schedule/assignments/$id/status", $token, ['status' => 'refused'])['data']['status']);
        $this->em->clear();
        self::assertSame(1, $this->em->getRepository(\App\Entity\Alert::class)->count([]));
        // The withdrawal already asked for a replacement (or nobody could be reached): no second request.
        $pending = $this->em->getRepository(\App\Entity\ReplacementRequest::class)->count(['state' => \App\Entity\ReplacementRequest::OPEN]);
        $response = $this->send('POST', "/schedule/assignments/$id/replacement", $token);
        self::assertSame(409, $this->code());
        self::assertStringContainsString($pending > 0 ? 'already under way' : 'No request sent', $response['error']['message']);
        self::assertSame($pending, $this->em->getRepository(\App\Entity\ReplacementRequest::class)->count(['state' => \App\Entity\ReplacementRequest::OPEN]));
        self::assertSame('planned', $this->send('PUT', "/schedule/assignments/$id/status", $token, ['status' => 'planned'])['data']['status']);
    }

    public function testADepartmentCoordinatorOnlyWritesTheirDuties(): void
    {
        $this->demo();
        $event = $this->em->getRepository(\App\Entity\Event::class)->findOneBy([]);
        $welcome = new \App\Entity\Duty($event, 'accueil', 'Accueil', 'ACCUEIL');
        $this->em->persist($welcome);
        $quarter = $this->em->getRepository(\App\Entity\Quarter::class)->findOneBy([]);
        $outside = new \App\Entity\Assignment($quarter, new \DateTimeImmutable($quarter->getSaturdays()[0]), $welcome, 0);
        $outside->assign($this->person(['name' => 'SACHA']), 'SACHA', \App\Entity\Assignment::BY_AGENT);
        $this->em->persist($outside);
        $this->em->flush();
        $token = $this->token(DemoData::DEPARTMENT_ADMIN);

        $this->send('PUT', '/schedule/assignments/'.$outside->getId().'/status', $token, ['status' => 'confirmed']);
        self::assertSame(403, $this->code());
        $this->send('POST', '/schedule/assignments', $token, ['date' => $quarter->getSaturdays()[0], 'duty_id' => $welcome->getId(), 'person_id' => $this->person(['name' => 'SACHA'])->getId()]);
        self::assertSame(403, $this->code());
        $this->send('PATCH', '/people/'.$this->person(['name' => 'SACHA'])->getId(), $token, ['first_name' => 'Sasha']);
        self::assertSame(403, $this->code());
    }

    public function testEditARecord(): void
    {
        $this->demo();
        $token = $this->token(DemoData::SUPER_ADMIN);
        $sacha = $this->person(['name' => 'SACHA']);
        $id = $sacha->getId();
        $sound = $this->em->getRepository(\App\Entity\Role::class)->findOneBy(['label' => 'Sonorisation']);
        $brouzils = $this->em->getRepository(\App\Entity\Venue::class)->findOneBy(['name' => 'Les Brouzils']);
        self::assertNotNull($sacha->getWhatsappConsentAt());

        $response = $this->send('PATCH', "/people/$id", $token, ['last_name' => 'roussel', 'phone' => '06 39 98 00 77', 'roles' => [$sound->getId()], 'venue_id' => $brouzils->getId(), 'address' => ['street' => '', 'postcode' => '', 'town' => '']]);
        self::assertSame(200, $this->code(), json_encode($response));
        $data = $response['data'];
        self::assertSame(['SACHA', 'Sacha Roussel', '+33639980077', ['Sonorisation'], 'Les Brouzils'], [$data['name'], $data['full_name'], $data['contact']['phone'], array_column($data['roles'], 'label'), $data['venue']['name']]);
        $this->em->clear();
        self::assertNull($this->em->find(\App\Entity\Person::class, $id)->getWhatsappConsentAt(), 'un nouveau numéro demande un nouvel accord');

        // The first name changes: the schedule name follows, the old one is still recognised.
        $data = $this->send('PATCH', "/people/$id", $token, ['first_name' => 'Sasha', 'whatsapp_consent' => true])['data'];
        self::assertSame(['SASHA', ['SACHA']], [$data['name'], $data['aliases']]);

        $response = $this->send('PATCH', "/people/$id", $token, ['first_name' => '', 'email' => 'claire@example.org', 'phone' => '12', 'channel' => 'pigeon', 'roles' => [999999], 'admin' => true]);
        self::assertSame(422, $this->code());
        self::assertSame(['admin'], array_keys($response['error']['fields']), 'un champ non modifiable est refusé d’abord');
        $response = $this->send('PATCH', "/people/$id", $token, ['first_name' => '', 'email' => 'claire@example.org', 'phone' => '12', 'channel' => 'pigeon', 'roles' => [999999]]);
        self::assertEqualsCanonicalizing(['first_name', 'email', 'phone', 'channel', 'roles'], array_keys($response['error']['fields']));
        $this->em->clear();
        self::assertSame('Sasha', $this->em->find(\App\Entity\Person::class, $id)->getEnteredFirstName(), 'rien n’est enregistré');
        self::assertSame(404, $this->send('PATCH', '/people/999999', $token, ['first_name' => 'X'])['error']['code']);
    }

    public function testTheGoogleSheetIsWrittenAndASheetChangeWins(): void
    {
        $sheets = static::getContainer()->get(FakeSheets::class);
        $sheets->files['sheet-api-0000000000'] = FakeSheets::schedule();
        $quarter = new \App\Entity\Quarter('T1', 'sheet-api-0000000000');
        $this->em->persist($quarter);
        $this->knowVolunteers($this->em);
        $admin = new \App\Entity\Person('ALEX');
        $admin->identify('Alex', 'Bertin');
        $admin->setAdmin(true);
        $admin->setEmail('alex@example.org');
        $admin->setPassword('empreinte-de-test');
        $this->em->persist($admin);
        $this->em->flush();
        static::getContainer()->get(Synchronizer::class)->pull($quarter);
        $token = $this->token('alex@example.org');

        $slot = null;
        foreach ($this->em->getRepository(\App\Entity\Assignment::class)->findBy(['quarter' => $quarter], ['date' => 'ASC', 'id' => 'ASC']) as $a) {
            if (null !== $a->getPerson()) {
                $slot = $a;
                break;
            }
        }
        $replacement = $this->person(['name' => 'ARTHUR']);
        $replacement->setRoles([...$replacement->getRoles(), $slot->getDuty()->getRole()]);
        $this->em->flush();
        $sheets->writes = [];

        $response = $this->send('PUT', '/schedule/assignments/'.$slot->getId().'/person', $token, ['person_id' => $replacement->getId(), 'status' => 'confirmed']);
        self::assertSame(200, $this->code(), json_encode($response));
        self::assertSame(['ARTHUR', 'confirmed'], [$response['data']['person']['name'], $response['data']['status']]);
        self::assertNotEmpty($sheets->writes, 'le Google Sheet est écrit');
        self::assertStringContainsString('ARTHUR', json_encode($sheets->writes));

        // Someone changed the cell in the Sheet in the meantime: nothing is written.
        $this->em->createQuery('UPDATE '.\App\Entity\SyncedCell::class.' c SET c.value = :autre')->setParameter('autre', 'modifié à la main')->execute();
        $sheets->writes = [];
        $this->em->clear();
        $hugo = $this->person(['name' => 'HUGO']);
        $hugo->setRoles([...$hugo->getRoles(), $this->em->find(\App\Entity\Assignment::class, $slot->getId())->getDuty()->getRole()]);
        $this->em->flush();
        $response = $this->send('PUT', '/schedule/assignments/'.$slot->getId().'/person', $token, ['person_id' => $hugo->getId()]);
        self::assertSame(409, $this->code(), json_encode($response));
        self::assertSame([], $sheets->writes);
    }
}
