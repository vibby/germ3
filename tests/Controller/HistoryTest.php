<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\Duty;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Entity\ScheduleChange;
use App\Planning\History\ChangeContext;
use App\Planning\History\Channel;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeSheets;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HistoryTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;

    private const SHEET = 'sheet-de-test-0000000000';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Quarter $quarter;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        static::getContainer()->get(FakeSheets::class)->files[self::SHEET] = FakeSheets::schedule();
        $this->quarter = new Quarter('T1', self::SHEET);
        $this->em->persist($this->quarter);
        $this->knowVolunteers($this->em);
        $this->em->flush();
        $this->sync();
    }

    private function sync(): void
    {
        static::getContainer()->get(Synchronizer::class)->pull($this->quarter);
    }

    /** @return list<ScheduleChange> the latest first */
    private function changes(): array
    {
        return static::getContainer()->get(\App\Repository\ScheduleChangeRepository::class)->latest();
    }

    /** The Sound slot of JULES on 2 January. */
    private function julesSlot(): Assignment
    {
        $sound = Given::found($this->em->getRepository(Duty::class)->findOneBy(['key' => 'sonorisation']));

        return Given::found($this->em->getRepository(Assignment::class)->findOneBy(['duty' => $sound, 'date' => new \DateTimeImmutable('2027-01-02'), 'nameInSheet' => 'JULES']));
    }

    private function person(string $name): Person
    {
        return Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => $name]));
    }

    private function logOut(): void
    {
        static::getContainer()->get('security.token_storage')->setToken(null);
    }

    public function testTheFirstImportIsNotAChange(): void
    {
        self::assertSame([], $this->changes());
        $this->client->request('GET', '/fr/historique');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.g-empty', 'Pas encore de changement');
    }

    public function testAChangeInTheSheet(): void
    {
        static::getContainer()->get(FakeSheets::class)->files[self::SHEET][8][2] = "IRIS\nKARL";
        $this->sync();

        $change = Given::first($this->changes());
        self::assertSame('JULES', $change->getBefore());
        self::assertSame('KARL', $change->getAfter());
        self::assertSame('Sonorisation', $change->getDuty());
        self::assertSame(Channel::Sheet, $change->getChannel());
        self::assertNull($change->getActor());

        $this->client->request('GET', '/fr/historique');
        self::assertSelectorTextContains('tbody tr', 'JULES');
        self::assertSelectorTextContains('tbody tr', 'KARL');
        self::assertSelectorTextContains('tbody tr', 'Google Sheet');
        self::assertSelectorTextContains('tbody tr', 'samedi 2 janv.');
    }

    public function testAnErasedNameLeavesTheSlotFree(): void
    {
        static::getContainer()->get(FakeSheets::class)->files[self::SHEET][8][2] = 'IRIS';
        $this->sync();

        $change = Given::first($this->changes());
        self::assertSame('JULES', $change->getBefore());
        self::assertSame('', $change->getAfter());
        self::assertSame(Channel::Sheet, $change->getChannel());
    }

    public function testWithoutARequestItIsGerm(): void
    {
        // A coordinator's session does not count outside their pages: here, a task of germ.
        self::assertTrue(static::getContainer()->get(Synchronizer::class)->replace($this->julesSlot(), $this->person('HUGO')));

        $change = Given::first($this->changes());
        self::assertSame(['JULES', 'HUGO'], [$change->getBefore(), $change->getAfter()]);
        self::assertSame(Channel::Automatic, $change->getChannel());
        self::assertNull($change->getActor());
        self::assertSame(Status::Planned, $change->getStatusBefore());
        self::assertSame(Status::Confirmed, $change->getStatusAfter());
    }

    public function testAVolunteerTakesAFreedSlot(): void
    {
        $this->logOut();
        $hugo = $this->person('HUGO');
        static::getContainer()->get(ChangeContext::class)->during(Channel::Replacement, $hugo->getName(), fn () => static::getContainer()->get(Synchronizer::class)->replace($this->julesSlot(), $hugo));

        $change = Given::first($this->changes());
        self::assertSame(Channel::Replacement, $change->getChannel());
        self::assertSame('HUGO', $change->getActor());
    }

    public function testAVolunteerConfirms(): void
    {
        $this->logOut();
        $this->julesSlot()->setStatus(Status::Confirmed);
        $this->em->flush();

        $change = Given::first($this->changes());
        self::assertFalse($change->isNewName());
        self::assertSame(Channel::Reply, $change->getChannel());
        self::assertSame('JULES', $change->getActor());
        self::assertSame(Status::Confirmed, $change->getStatusAfter());

        self::connect($this->client)->request('GET', '/fr/historique?name=jul');
        self::assertSelectorTextContains('tbody tr', 'Confirmé');
        self::assertSelectorTextContains('tbody tr', 'Réponse');
        $this->client->request('GET', '/fr/historique?name=ZOÉ');
        self::assertSelectorExists('.g-empty');
    }

    public function testFilterByQuarter(): void
    {
        $this->logOut();
        $this->julesSlot()->setStatus(Status::Confirmed);
        $this->em->flush();
        $other = new Quarter('T2', 'autre-sheet-000000000000');
        $this->em->persist($other);
        $this->em->flush();

        self::connect($this->client)->request('GET', '/fr/historique?quarter='.$this->quarter->getId());
        self::assertSelectorCount(1, 'tbody tr');
        $this->client->request('GET', '/fr/historique?quarter='.$other->getId());
        self::assertSelectorExists('.g-empty');
    }

    public function testTheRecordAndTheScheduleLinkToIt(): void
    {
        $this->client->request('GET', '/fr/personnes/'.$this->person('JULES')->getId());
        self::assertSelectorExists('a[href="/fr/historique?name=JULES"]');
        $this->client->request('GET', '/en/history');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'History');
    }
}
