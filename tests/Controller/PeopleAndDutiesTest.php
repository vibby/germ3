<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\Duty;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Planning\Sync\Synchronizer;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeSheets;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PeopleAndDutiesTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;

    private const SHEET = 'sheet-de-test-0000000000';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
    }

    /**
     * "name" is the first name; with no surname given, the record is called "Test".
     *
     * @param array<mixed> $fields
     */
    private function save(string $address, array $fields): void
    {
        if (str_starts_with($address, '/fr/personnes/')) {
            if (isset($fields['name'])) {
                $fields['first_name'] = $fields['name'];
                unset($fields['name']);
            }
            $fields += ['last_name' => 'Test'];
        }
        $crawler = $this->client->request('GET', $address);
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), $fields);
    }

    private function person(string $name): ?Person
    {
        return $this->em->getRepository(Person::class)->findOneBy(['name' => $name]);
    }

    private function duty(string $key): ?Duty
    {
        return $this->em->getRepository(Duty::class)->findOneBy(['key' => $key]);
    }

    private function sync(): \App\Planning\Sync\Report
    {
        $quarter = $this->em->getRepository(Quarter::class)->findOneBy([]);
        if (null === $quarter) {
            static::getContainer()->get(FakeSheets::class)->files[self::SHEET] = FakeSheets::schedule();
            $quarter = new Quarter('T1', self::SHEET);
            $this->em->persist($quarter);
            $this->knowVolunteers($this->em);
            $this->em->flush();
        }

        return static::getContainer()->get(Synchronizer::class)->pull($quarter);
    }

    public function testLifecycleOfAPerson(): void
    {
        $soundDuty = (string) Given::found($this->duty('sonorisation'))->getRole()->getId();
        $this->save('/fr/personnes/nouvelle', ['name' => 'zoé', 'alias' => 'Zozo, zo', 'roles' => [1 => $soundDuty]]); // Slides, Sound, Video
        self::assertResponseRedirects('/fr/personnes');
        $this->client->followRedirect();
        self::assertSelectorTextContains('tbody', 'Zoé');
        self::assertSelectorTextContains('tbody', 'Sonorisation');

        $zoe = Given::found($this->person('ZOÉ'));
        self::assertSame(['ZOZO', 'ZO'], $zoe->getAlias());
        $form = $this->client->request('GET', '/fr/personnes/'.$zoe->getId())->selectButton('Enregistrer')->form(['first_name' => 'Zélie', 'last_name' => 'Test', 'alias' => '']);
        $roles = $form['roles'];
        self::assertIsArray($roles);
        $soundRole = $roles[1];
        self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\ChoiceFormField::class, $soundRole);
        self::assertTrue($soundRole->hasValue());
        $soundRole->untick();
        $this->client->submit($form);
        self::assertResponseRedirects('/fr/personnes');
        $zoe = Given::found($this->person('ZÉLIE'));
        self::assertSame(['ZOÉ'], $zoe->getAlias());
        self::assertSame([], $zoe->getRoles());

        $crawler = $this->client->request('GET', '/fr/personnes/'.$zoe->getId());
        $this->client->submit($crawler->selectButton('Supprimer')->form());
        self::assertResponseRedirects('/fr/personnes');
        self::assertSame(0, $this->em->getRepository(Person::class)->count([]));
    }

    public function testPhoneAndWhatsappLink(): void
    {
        $this->save('/fr/personnes/nouvelle', ['name' => 'Zoé', 'phone' => '06 39 98']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'numéro de téléphone');
        self::assertInputValueSame('phone', '06 39 98');

        $this->save('/fr/personnes/nouvelle', ['name' => 'Zoé', 'phone' => '06.39.98.00.01']);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('tbody', '06 39 98 00 01');
        self::assertSame('https://wa.me/33639980001', $crawler->filter('tbody a[href*="wa.me"]')->attr('href'));

        $zoe = Given::found($this->person('ZOÉ'));
        self::assertSame('+33639980001', $zoe->getPhone());
        $this->save('/fr/personnes/'.$zoe->getId(), ['phone' => '']);
        self::assertNull(Given::found($this->person('ZOÉ'))->getPhone());
    }

    public function testReceiveMessagesByEmail(): void
    {
        $this->save('/fr/personnes/nouvelle', ['name' => 'Zoé', 'channel' => 'email']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'adresse e-mail pour que cette personne reçoive les messages');

        $this->save('/fr/personnes/nouvelle', ['name' => 'Zoé', 'channel' => 'email', 'email' => 'zoe@example.org']);
        self::assertResponseRedirects('/fr/personnes');
        $zoe = Given::found($this->person('ZOÉ'));
        self::assertTrue($zoe->receivesByEmail());
        self::assertFalse($zoe->isAdmin(), 'une adresse e-mail ne donne pas accès à germ');
        $crawler = $this->client->request('GET', '/fr/personnes/'.$zoe->getId());
        self::assertSame('email', $crawler->filter('input[name=channel][checked]')->attr('value'));
    }

    public function testTwoPeopleCannotHaveTheSameName(): void
    {
        $this->save('/fr/personnes/nouvelle', ['name' => 'Félix', 'last_name' => 'Morel', 'alias' => 'Féfé, Félix M., Félix Morel']);
        // The first name is taken: the schedule name takes the surname's initial.
        $this->save('/fr/personnes/nouvelle', ['name' => 'fefe', 'last_name' => 'Durand']);
        self::assertResponseRedirects('/fr/personnes');
        self::assertSame('Fefe Durand', Given::found($this->person('FEFE D.'))->getFullName());
        // The initial too: the full name.
        $this->save('/fr/personnes/nouvelle', ['name' => 'Fefe', 'last_name' => 'Dupuis']);
        self::assertNotNull($this->person('FEFE DUPUIS'));
        // Everything is taken: refused.
        $this->save('/fr/personnes/nouvelle', ['name' => 'Félix', 'last_name' => 'Morel']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'désigne déjà FÉLIX');
        self::assertSame(3, $this->em->getRepository(Person::class)->count([]));
    }

    public function testFirstNameAndSurnameAreRequired(): void
    {
        $this->save('/fr/personnes/nouvelle', ['name' => 'Zoé', 'last_name' => ' ']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'Indiquez le nom de famille.');
        $this->save('/fr/personnes/nouvelle', ['name' => '', 'last_name' => 'Garnier']);
        self::assertSelectorTextContains('.is-error', 'Indiquez le prénom.');

        // A record that came from the Google Sheet is to be completed: its name suggests the first name.
        $this->em->persist(new Person('ROSE'));
        $this->em->flush();
        $rose = Given::found($this->person('ROSE'));
        $crawler = $this->client->request('GET', '/fr/personnes');
        self::assertSelectorTextContains('tbody', 'à compléter');
        $crawler = $this->client->request('GET', '/fr/personnes/'.$rose->getId());
        self::assertInputValueSame('first_name', 'Rose');
        self::assertInputValueSame('last_name', '');
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['last_name' => 'Leclerc']));
        self::assertResponseRedirects('/fr/personnes');
        $this->em->clear();
        $rose = Given::found($this->person('ROSE'));
        self::assertSame('Rose Leclerc', $rose->getFullName());
        self::assertSame([], $rose->getAlias(), 'le nom du planning ne change pas');
        $this->client->request('GET', '/fr/personnes?name=lecl');
        self::assertSelectorTextContains('tbody', 'Rose Leclerc');
    }

    public function testAddingAPersonAttachesUnknownNames(): void
    {
        $this->sync();
        static::getContainer()->get(FakeSheets::class)->type(self::SHEET, 'D8', "HUGO\nZOÉ");
        $this->sync();
        self::assertSame(1, $this->em->getRepository(Assignment::class)->count(['person' => null]));

        $this->save('/fr/personnes/nouvelle', ['name' => 'Zoé']);

        self::assertSame(0, $this->em->getRepository(Assignment::class)->count(['person' => null]));
    }

    public function testANewDutyImportsItsRowAndItsPeople(): void
    {
        $this->sync();
        self::assertSame([], Given::found($this->person('ALINE'))->getRoles());

        $this->save('/fr/postes/nouveau', ['label' => 'Entretien', 'sheet_label' => 'Entretien', 'slots' => '3']);
        self::assertResponseRedirects('/fr/postes');
        $report = $this->sync();

        self::assertSame([], $report->alerts);
        self::assertSame([], $report->changes);
        self::assertTrue(Given::found($this->person('ALINE'))->canTakeDuty(Given::found($this->duty('entretien'))));
        $crawler = $this->client->request('GET', '/fr/planning');
        // Three slots for cleaning in the first week.
        $maintenance = $crawler->filter('.g-week')->first()->filter('.g-duties > div')->reduce(fn ($d) => 'Entretien' === $d->filter('dt')->text());
        self::assertCount(3, $maintenance->filter('.g-chip'));
        self::assertStringContainsString('Cécile', $maintenance->text());
    }

    public function testEditAndDeleteADuty(): void
    {
        $this->sync();
        $soundDuty = Given::found($this->duty('sonorisation'));
        $this->save('/fr/postes/'.$soundDuty->getId(), ['label' => 'Son', 'slots' => '3']);
        self::assertResponseRedirects('/fr/postes');
        self::assertSame('Son', Given::found($this->duty('sonorisation'))->getLabel());
        self::assertSame('Son', Given::found($this->person('IRIS'))->getRoles()[0]->getLabel(), 'Le rôle est renommé, Iris le garde.');
        // The row is read again without changing anything in the schedule.
        self::assertSame([], $this->sync()->changes);

        $id = $soundDuty->getId();
        $crawler = $this->client->request('GET', '/fr/postes/'.$id);
        $this->client->submit($crawler->selectButton('Supprimer')->form());
        self::assertResponseRedirects('/fr/postes');
        $this->em->clear();
        self::assertNull($this->duty('sonorisation'));
        self::assertSame(0, $this->em->getRepository(Assignment::class)->count(['duty' => $id]));
        self::assertNotNull($this->person('IRIS'));
        $this->sync();
        $this->client->request('GET', '/fr/planning');
        self::assertResponseIsSuccessful();
    }

    public function testJoiningTwoDutiesRereadsTheSharedCell(): void
    {
        $this->sync();
        $crawler = $this->client->request('GET', '/fr/postes/'.Given::found($this->duty('video'))->getId());
        $this->client->submit($crawler->selectButton('Supprimer')->form());
        $this->save('/fr/postes/'.Given::found($this->duty('diaporama'))->getId(), ['slots' => '2']);
        self::assertResponseRedirects('/fr/postes');
        $this->sync();

        // Félix and Gaspard, Hugo, Gaspard and Félix.
        self::assertSame(5, $this->em->getRepository(Assignment::class)->count(['duty' => $this->duty('diaporama')]));
    }

    public function testTwoDutiesCannotReadTheSameRow(): void
    {
        $this->save('/fr/postes/nouveau', ['label' => 'Vidéo', 'sheet_label' => 'DIAPORAMAS PROD. VIDÉO', 'slots' => '1']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'déjà celle du poste « Diaporama »');
    }
}
