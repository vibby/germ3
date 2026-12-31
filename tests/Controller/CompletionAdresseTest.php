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
        $this->client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
    }

    private function enregistrer(\App\Entity\Person $personne, array $champs): void
    {
        $crawler = $this->client->request('GET', '/personnes/'.$personne->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), $champs);
    }

    private function zoe(): \App\Entity\Person
    {
        $zoe = new \App\Entity\Person('ZOÉ');
        $zoe->identify(mb_convert_case($zoe->getName(), \MB_CASE_TITLE), 'Test');
        $this->em->persist($zoe);
        $this->em->flush();

        return $zoe;
    }

    private function relire(\App\Entity\Person $personne): \App\Entity\Person
    {
        $this->em->clear();

        return $this->em->find(\App\Entity\Person::class, $personne->getId());
    }

    public function testUnSeulCodePostalOuUneSeuleCommuneSeComplete(): void
    {
        $zoe = $this->zoe();
        $this->enregistrer($zoe, ['rue' => '', 'code_postal' => '', 'commune' => 'st herblain']);
        self::assertResponseRedirects();
        $zoe = $this->relire($zoe);
        self::assertSame(['44800', 'Saint-Herblain'], [$zoe->getPostcode(), $zoe->getTown()]);

        $this->enregistrer($zoe, ['rue' => '', 'code_postal' => '44300', 'commune' => '']);
        self::assertResponseRedirects();
        self::assertSame(['44300', 'Nantes'], [$this->relire($zoe)->getPostcode(), $this->relire($zoe)->getTown()]);
    }

    public function testPlusieursPossibilitesDemandentDePreciser(): void
    {
        $zoe = $this->zoe();
        foreach ([
            [['code_postal' => '', 'commune' => 'Nantes'], 'code_postal', 'Plusieurs codes postaux pour Nantes (44000, 44100, 44200, 44300) : précisez-le.'],
            [['code_postal' => '', 'commune' => 'Saint-Denis'], 'code_postal', 'Plusieurs communes s’appellent Saint-Denis : indiquez le code postal.'],
            [['code_postal' => '', 'commune' => 'Nulle-part'], 'commune', 'La commune « Nulle-part » n’a pas été trouvée'],
            [['code_postal' => '44470', 'commune' => ''], 'commune', 'Plusieurs communes ont le code postal 44470 (Carquefou, Thouaré-sur-Loire) : précisez-la.'],
            [['code_postal' => '44999', 'commune' => ''], 'code_postal', 'Aucune commune n’a le code postal 44999'],
        ] as [$champs, $champ, $message]) {
            $this->enregistrer($zoe, ['rue' => '1 rue du Jardin'] + $champs);
            self::assertResponseStatusCodeSame(422);
            // Le message est sous le champ à préciser, marqué invalide.
            self::assertSelectorTextContains('#champ-'.$champ.'-erreur', $message);
            self::assertSelectorExists('#champ-'.$champ.'[aria-invalid="true"]');
        }
        self::assertNull($this->relire($zoe)->getAddress());
    }

    public function testUnServiceEnPanneOuUnCodeEtrangerNeBloquentPas(): void
    {
        $zoe = $this->zoe();
        static::getContainer()->get(FauxCommunes::class)->enPanne = true;
        $this->enregistrer($zoe, ['rue' => '', 'code_postal' => '', 'commune' => 'Nantes']);
        self::assertResponseRedirects();
        self::assertSame('Nantes', $this->relire($zoe)->getTown());

        $this->enregistrer($zoe, ['rue' => '', 'code_postal' => 'SW1A 1AA', 'commune' => '']);
        self::assertResponseRedirects();
    }

    public function testSurLaPageDesReglagesLeMessageTutoie(): void
    {
        $zoe = $this->zoe();
        $maintenant = new \DateTimeImmutable();
        $this->em->persist(new \App\Entity\PersonalLink($zoe, hash('sha256', 'jeton-de-test-commune'), $maintenant, $maintenant->modify('+1 day')));
        $this->em->flush();
        $jeton = '/mon-compte/jeton-de-test-commune';
        $formulaire = $this->client->request('GET', $jeton)->selectButton('Enregistrer mes choix')->form();
        $formulaire['canal']->select('email');
        $this->client->submit($formulaire, ['code_postal' => '', 'commune' => 'Nantes']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#champ-code_postal-erreur', 'précise-le');

        $formulaire = $this->client->request('GET', $jeton)->selectButton('Enregistrer mes choix')->form();
        $formulaire['canal']->select('email');
        $this->client->submit($formulaire, ['code_postal' => '44800', 'commune' => '']);
        self::assertResponseRedirects();
        self::assertSame('Saint-Herblain', $this->relire($zoe)->getTown());
    }
}
