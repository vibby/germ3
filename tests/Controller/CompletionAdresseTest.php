<?php

namespace App\Tests\Controller;

use App\Entity\Person;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxCommunes;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Le code postal d'après la commune, la commune d'après le code postal. */
final class CompletionAdresseTest extends WebTestCase
{
    use BaseVide;
    use Connexion;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
    }

    private function save(\App\Entity\Person $person, array $fields): void
    {
        $crawler = $this->client->request('GET', '/personnes/'.$person->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), $fields);
    }

    private function zoe(): \App\Entity\Person
    {
        $zoe = new \App\Entity\Person('ZOÉ');
        $zoe->identify(mb_convert_case($zoe->getName(), \MB_CASE_TITLE), 'Test');
        $this->em->persist($zoe);
        $this->em->flush();

        return $zoe;
    }

    private function reread(\App\Entity\Person $person): \App\Entity\Person
    {
        $this->em->clear();

        return $this->em->find(\App\Entity\Person::class, $person->getId());
    }

    public function testUnSeulCodePostalOuUneSeuleCommuneSeComplete(): void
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

    public function testPlusieursPossibilitesDemandentDePreciser(): void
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
            // Le message est sous le champ à préciser, marqué invalide.
            self::assertSelectorTextContains('#field-'.$field.'-error', $message);
            self::assertSelectorExists('#field-'.$field.'[aria-invalid="true"]');
        }
        self::assertNull($this->reread($zoe)->getAddress());
    }

    public function testUnServiceEnPanneOuUnCodeEtrangerNeBloquentPas(): void
    {
        $zoe = $this->zoe();
        static::getContainer()->get(FauxCommunes::class)->broken = true;
        $this->save($zoe, ['street' => '', 'postcode' => '', 'town' => 'Nantes']);
        self::assertResponseRedirects();
        self::assertSame('Nantes', $this->reread($zoe)->getTown());

        $this->save($zoe, ['street' => '', 'postcode' => 'SW1A 1AA', 'town' => '']);
        self::assertResponseRedirects();
    }

    public function testSurLaPageDesReglagesLeMessageTutoie(): void
    {
        $zoe = $this->zoe();
        $now = new \DateTimeImmutable();
        $this->em->persist(new \App\Entity\PersonalLink($zoe, hash('sha256', 'jeton-de-test-commune'), $now, $now->modify('+1 day')));
        $this->em->flush();
        $token = '/mon-compte/jeton-de-test-commune';
        $form = $this->client->request('GET', $token)->selectButton('Enregistrer mes choix')->form();
        $form['channel']->select('email');
        $this->client->submit($form, ['postcode' => '', 'town' => 'Nantes']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#field-postcode-error', 'précise-le');

        $form = $this->client->request('GET', $token)->selectButton('Enregistrer mes choix')->form();
        $form['channel']->select('email');
        $this->client->submit($form, ['postcode' => '44800', 'town' => '']);
        self::assertResponseRedirects();
        self::assertSame('Saint-Herblain', $this->reread($zoe)->getTown());
    }
}
