<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\ReceivedMessage;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ExpediteursInconnusTest extends WebTestCase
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
        $iris = new \App\Entity\Person('IRIS');
        $iris->setPhone('+33639980001');
        $this->em->persist($iris);
        $this->em->persist(new \App\Entity\Person('HUGO'));
        $this->em->flush();
    }

    private function recevoir(string $id, ?string $numero, string $profil, string $expediteur, string $jour = '2027-01-10'): void
    {
        $this->em->persist(new \App\Entity\ReceivedMessage($id, null, $numero, $expediteur, $profil, 'Bonjour '.$id, new \DateTimeImmutable($jour)));
        $this->em->flush();
    }

    private function personne(string $nom): ?\App\Entity\Person
    {
        $this->em->clear();

        return $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => $nom]);
    }

    private function sansPersonne(): int
    {
        return $this->em->getRepository(\App\Entity\ReceivedMessage::class)->count(['person' => null]);
    }

    public function testCreerLaPersonne(): void
    {
        $trimestre = new \App\Entity\Quarter('T1', 'sheet-de-test-0000000000');
        $this->em->persist($trimestre);
        $poste = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy([], ['id' => 'ASC']);
        $place = new \App\Entity\Assignment($trimestre, new \DateTimeImmutable('2027-01-16'), $poste, 0);
        $place->assign(null, 'ZOÉ', \App\Entity\Assignment::BY_SHEET);
        $this->em->persist($place);
        $this->recevoir('1', '+33639980009', 'Zoé Martin', 'FR.9');
        $this->recevoir('2', '+33639980009', 'Zoé Martin', 'FR.9', '2027-01-11');
        $this->recevoir('3', null, 'Zoé Martin', 'FR.9', '2027-01-09');

        $crawler = $this->client->request('GET', '/messages');
        self::assertSame('Zoé Martin', $crawler->filter('[data-inconnu] input[name=nom]')->first()->attr('value'));
        $formulaire = $crawler->selectButton('Créer')->form(['nom' => 'Zoé']);
        $this->client->submit($formulaire);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'ZOÉ est maintenant dans la liste');
        self::assertSame(0, $crawler->filter('#a-traiter')->count());

        $zoe = $this->personne('ZOÉ');
        self::assertSame('+33639980009', $zoe->getPhone());
        self::assertNull($zoe->getWhatsappConsentAt(), 'Écrire ne vaut pas accord.');
        self::assertCount(1, $zoe->getRoles());
        self::assertSame(0, $this->sansPersonne());

        // Le même formulaire renvoyé ne crée rien.
        $this->client->submit($formulaire, ['nom' => 'Zoé B.']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-error', 'déjà associé à ZOÉ');
        self::assertNull($this->personne('ZOÉ B.'));
    }

    public function testAccordEtNomDejaPris(): void
    {
        $this->recevoir('1', '+33639980009', '', 'FR.9');
        $this->client->request('GET', '/messages');
        $this->client->submitForm('Créer', ['nom' => 'Hugo']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-error', 'désigne déjà HUGO');
        self::assertSame(1, $this->sansPersonne());

        $this->client->submitForm('Créer', ['nom' => 'Hugo B.', 'accord_whatsapp' => true]);
        self::assertNotNull($this->personne('HUGO B.')->getWhatsappConsentAt());
    }

    public function testAssocierAUnePersonneConnue(): void
    {
        $this->recevoir('1', '+33639980008', 'Hugo Martin', 'FR.8');
        $this->recevoir('2', '+33639980007', 'Quelqu’un', 'FR.7', '2027-01-09');
        $crawler = $this->client->request('GET', '/messages');
        self::assertSame(2, $crawler->selectButton('Associer')->count());
        self::assertSame('Hugo', $crawler->filter('select[name=personne] option[selected]')->text(), 'Reconnu par son prénom.');
        $this->client->submit($crawler->selectButton('Associer')->eq(0)->form());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'reconnu comme HUGO');
        self::assertSelectorTextNotContains('.is-success', 'remplace');
        self::assertSame('+33639980008', $this->personne('HUGO')->getPhone());

        // Iris a changé de numéro : l'ancien est annoncé.
        $iris = (string) $this->personne('IRIS')->getId();
        $this->client->submit($crawler->selectButton('Associer')->form(['personne' => $iris]));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'remplace le 06 39 98 00 01');
        self::assertSame('+33639980007', $this->personne('IRIS')->getPhone());
        self::assertSame(0, $this->sansPersonne());
    }

    public function testSansNumeroLaFicheGardeLeSien(): void
    {
        $this->recevoir('1', null, 'iris_44', 'FR.1');
        $iris = (string) $this->personne('IRIS')->getId();
        $this->client->request('GET', '/messages');
        $this->client->submitForm('Associer', ['personne' => $iris]);

        self::assertSame('+33639980001', $this->personne('IRIS')->getPhone());
        self::assertSame(0, $this->sansPersonne());
    }
}
