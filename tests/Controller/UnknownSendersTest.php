<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\Duty;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Entity\ReceivedMessage;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class UnknownSendersTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $iris = new Person('IRIS');
        $iris->setPhone('+33639980001');
        $this->em->persist($iris);
        $this->em->persist(new Person('HUGO'));
        $this->em->flush();
    }

    private function receive(string $id, ?string $number, string $profile, string $sender, string $day = '2027-01-10'): void
    {
        $this->em->persist(new ReceivedMessage($id, null, $number, $sender, $profile, 'Bonjour '.$id, new \DateTimeImmutable($day)));
        $this->em->flush();
    }

    private function person(string $name): ?Person
    {
        $this->em->clear();

        return $this->em->getRepository(Person::class)->findOneBy(['name' => $name]);
    }

    private function withoutPerson(): int
    {
        return $this->em->getRepository(ReceivedMessage::class)->count(['person' => null]);
    }

    public function testCreateThePerson(): void
    {
        $quarter = new Quarter('T1', 'sheet-de-test-0000000000');
        $this->em->persist($quarter);
        $duty = Given::found($this->em->getRepository(Duty::class)->findOneBy([], ['id' => 'ASC']));
        $slot = new Assignment($quarter, new \DateTimeImmutable('2027-01-16'), $duty, 0);
        $slot->assign(null, 'ZOÉ', Assignment::BY_SHEET);
        $this->em->persist($slot);
        $this->receive('1', '+33639980009', 'Zoé Martin', 'FR.9');
        $this->receive('2', '+33639980009', 'Zoé Martin', 'FR.9', '2027-01-11');
        $this->receive('3', null, 'Zoé Martin', 'FR.9', '2027-01-09');

        $crawler = $this->client->request('GET', '/fr/messages');
        self::assertSame('Zoé Martin', $crawler->filter('[data-unknown] input[name=name]')->first()->attr('value'));
        $form = $crawler->selectButton('Créer')->form(['name' => 'Zoé']);
        $this->client->submit($form);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'ZOÉ est maintenant dans la liste');
        self::assertCount(0, $crawler->filter('#to-handle'));

        $zoe = Given::found($this->person('ZOÉ'));
        self::assertSame('+33639980009', $zoe->getPhone());
        self::assertNull($zoe->getWhatsappConsentAt(), 'Écrire ne vaut pas accord.');
        self::assertCount(1, $zoe->getRoles());
        self::assertSame(0, $this->withoutPerson());

        // The same form sent again creates nothing.
        $this->client->submit($form, ['name' => 'Zoé B.']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-error', 'déjà associé à ZOÉ');
        self::assertNull($this->person('ZOÉ B.'));
    }

    public function testConsentAndNameAlreadyTaken(): void
    {
        $this->receive('1', '+33639980009', '', 'FR.9');
        $this->client->request('GET', '/fr/messages');
        $this->client->submitForm('Créer', ['name' => 'Hugo']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-error', 'désigne déjà HUGO');
        self::assertSame(1, $this->withoutPerson());

        $this->client->submitForm('Créer', ['name' => 'Hugo B.', 'whatsapp_consent' => true]);
        self::assertNotNull(Given::found($this->person('HUGO B.'))->getWhatsappConsentAt());
    }

    public function testLinkToAKnownPerson(): void
    {
        $this->receive('1', '+33639980008', 'Hugo Martin', 'FR.8');
        $this->receive('2', '+33639980007', 'Quelqu’un', 'FR.7', '2027-01-09');
        $crawler = $this->client->request('GET', '/fr/messages');
        self::assertCount(2, $crawler->selectButton('Associer'));
        self::assertSame('Hugo', $crawler->filter('select[name=person] option[selected]')->text(), 'Reconnu par son prénom.');
        $this->client->submit($crawler->selectButton('Associer')->eq(0)->form());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'reconnu comme HUGO');
        self::assertSelectorTextNotContains('.is-success', 'remplace');
        self::assertSame('+33639980008', Given::found($this->person('HUGO'))->getPhone());

        // Iris changed her number: the old one is announced.
        $iris = (string) Given::found($this->person('IRIS'))->getId();
        $this->client->submit($crawler->selectButton('Associer')->form(['person' => $iris]));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'remplace le 06 39 98 00 01');
        self::assertSame('+33639980007', Given::found($this->person('IRIS'))->getPhone());
        self::assertSame(0, $this->withoutPerson());
    }

    public function testWithoutANumberTheRecordKeepsItsOwn(): void
    {
        $this->receive('1', null, 'iris_44', 'FR.1');
        $iris = (string) Given::found($this->person('IRIS'))->getId();
        $this->client->request('GET', '/fr/messages');
        $this->client->submitForm('Associer', ['person' => $iris]);

        self::assertSame('+33639980001', Given::found($this->person('IRIS'))->getPhone());
        self::assertSame(0, $this->withoutPerson());
    }
}
