<?php

namespace App\Tests\Controller;

use App\Entity\Person;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeTowns;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** The postcode from the town, the town from the postcode. */
final class AddressCompletionTest extends WebTestCase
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
    }

    /**
     * @param array<mixed> $fields
     */
    private function save(Person $person, array $fields): void
    {
        $crawler = $this->client->request('GET', '/fr/personnes/'.$person->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), $fields);
    }

    private function zoe(): Person
    {
        $zoe = new Person('ZOÉ');
        $zoe->identify(mb_convert_case($zoe->getName(), \MB_CASE_TITLE), 'Test');
        $this->em->persist($zoe);
        $this->em->flush();

        return $zoe;
    }

    private function reread(Person $person): Person
    {
        $this->em->clear();

        return Given::found($this->em->find(Person::class, $person->getId()));
    }

    public function testASinglePostcodeOrASingleTownIsCompleted(): void
    {
        $zoe = $this->zoe();
        $this->save($zoe, ['street' => '', 'postcode' => '', 'town' => 'st herblain']);
        self::assertResponseRedirects();
        $zoe = $this->reread($zoe);
        self::assertSame(['44800', 'Saint-Herblain'], [$zoe->getPostcode(), $zoe->getTown()]);

        $this->save($zoe, ['street' => '', 'postcode' => '44300', 'town' => '']);
        self::assertResponseRedirects();
        self::assertSame(['44300', 'Nantes'], [$this->reread($zoe)->getPostcode(), $this->reread($zoe)->getTown()]);
    }

    public function testSeveralPossibilitiesAskToSpecify(): void
    {
        $zoe = $this->zoe();
        foreach ([
            [['postcode' => '', 'town' => 'Nantes'], 'postcode', 'Plusieurs codes postaux pour Nantes (44000, 44100, 44200, 44300) : précisez-le.'],
            [['postcode' => '', 'town' => 'Saint-Denis'], 'postcode', 'Plusieurs communes s’appellent Saint-Denis : indiquez le code postal.'],
            [['postcode' => '', 'town' => 'Nulle-part'], 'town', 'La commune « Nulle-part » n’a pas été trouvée'],
            [['postcode' => '44470', 'town' => ''], 'town', 'Plusieurs communes ont le code postal 44470 (Carquefou, Thouaré-sur-Loire) : précisez-la.'],
            [['postcode' => '44999', 'town' => ''], 'postcode', 'Aucune commune n’a le code postal 44999'],
        ] as [$fields, $field, $message]) {
            $this->save($zoe, ['street' => '1 rue du Jardin'] + $fields);
            self::assertResponseStatusCodeSame(422);
            // The message is under the field to specify, marked invalid.
            self::assertSelectorTextContains('#field-'.$field.'-error', $message);
            self::assertSelectorExists('#field-'.$field.'[aria-invalid="true"]');
        }
        self::assertNull($this->reread($zoe)->getAddress());
    }

    public function testAServiceOutageOrAForeignCodeDoNotBlock(): void
    {
        $zoe = $this->zoe();
        static::getContainer()->get(FakeTowns::class)->broken = true;
        $this->save($zoe, ['street' => '', 'postcode' => '', 'town' => 'Nantes']);
        self::assertResponseRedirects();
        self::assertSame('Nantes', $this->reread($zoe)->getTown());

        $this->save($zoe, ['street' => '', 'postcode' => 'SW1A 1AA', 'town' => '']);
        self::assertResponseRedirects();
    }

    public function testOnTheSettingsPageTheMessageIsInformal(): void
    {
        $zoe = $this->zoe();
        $now = new \DateTimeImmutable();
        $this->em->persist(new \App\Entity\PersonalLink($zoe, hash('sha256', 'jeton-de-test-commune'), $now, $now->modify('+1 day')));
        $this->em->flush();
        $token = '/fr/mon-compte/jeton-de-test-commune';
        $form = $this->client->request('GET', $token)->selectButton('Enregistrer mes choix')->form();
        Given::choice($form, 'channel')->select('email');
        $this->client->submit($form, ['postcode' => '', 'town' => 'Nantes']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#field-postcode-error', 'précise-le');

        $form = $this->client->request('GET', $token)->selectButton('Enregistrer mes choix')->form();
        Given::choice($form, 'channel')->select('email');
        $this->client->submit($form, ['postcode' => '44800', 'town' => '']);
        self::assertResponseRedirects();
        self::assertSame('Saint-Herblain', $this->reread($zoe)->getTown());
    }
}
