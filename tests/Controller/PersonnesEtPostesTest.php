<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Sync\Synchronizer;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PersonnesEtPostesTest extends WebTestCase
{
    use BaseVide;
    use Connexion;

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

    /** « nom » est le prénom ; sans nom de famille donné, la fiche s'appelle « Test ». */
    private function save(string $address, array $fields): void
    {
        if (str_starts_with($address, '/personnes/')) {
            if (isset($fields['name'])) {
                $fields['first_name'] = $fields['name'];
                unset($fields['name']);
            }
            $fields += ['last_name' => 'Test'];
        }
        $crawler = $this->client->request('GET', $address);
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), $fields);
    }

    private function person(string $name): ?\App\Entity\Person
    {
        return $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => $name]);
    }

    private function duty(string $key): ?\App\Entity\Duty
    {
        return $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => $key]);
    }

    private function sync(): \App\Planning\Sync\Report
    {
        $quarter = $this->em->getRepository(\App\Entity\Quarter::class)->findOneBy([]);
        if (null === $quarter) {
            static::getContainer()->get(FauxSheets::class)->files[self::SHEET] = FauxSheets::schedule();
            $quarter = new \App\Entity\Quarter('T1', self::SHEET);
            $this->em->persist($quarter);
            $this->knowVolunteers($this->em);
            $this->em->flush();
        }

        return static::getContainer()->get(Synchronizer::class)->pull($quarter);
    }

    public function testCycleDeVieDUnePersonne(): void
    {
        $soundDuty = (string) $this->duty('sonorisation')->getRole()->getId();
        $this->save('/personnes/nouvelle', ['name' => 'zoé', 'alias' => 'Zozo, zo', 'roles' => [1 => $soundDuty]]); // Diaporama, Sonorisation, Vidéo
        self::assertResponseRedirects('/personnes');
        $this->client->followRedirect();
        self::assertSelectorTextContains('tbody', 'Zoé');
        self::assertSelectorTextContains('tbody', 'Sonorisation');

        $zoe = $this->person('ZOÉ');
        self::assertSame(['ZOZO', 'ZO'], $zoe->getAlias());
        $form = $this->client->request('GET', '/personnes/'.$zoe->getId())->selectButton('Enregistrer')->form(['first_name' => 'Zélie', 'last_name' => 'Test', 'alias' => '']);
        self::assertTrue($form['roles'][1]->hasValue());
        $form['roles'][1]->untick();
        $this->client->submit($form);
        self::assertResponseRedirects('/personnes');
        $zoe = $this->person('ZÉLIE');
        self::assertSame(['ZOÉ'], $zoe->getAlias());
        self::assertSame([], $zoe->getRoles());

        $crawler = $this->client->request('GET', '/personnes/'.$zoe->getId());
        $this->client->submit($crawler->selectButton('Supprimer')->form());
        self::assertResponseRedirects('/personnes');
        self::assertSame(0, $this->em->getRepository(\App\Entity\Person::class)->count([]));
    }

    public function testTelephoneEtLienWhatsapp(): void
    {
        $this->save('/personnes/nouvelle', ['name' => 'Zoé', 'phone' => '06 39 98']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'numéro de téléphone');
        self::assertInputValueSame('phone', '06 39 98');

        $this->save('/personnes/nouvelle', ['name' => 'Zoé', 'phone' => '06.39.98.00.01']);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('tbody', '06 39 98 00 01');
        self::assertSame('https://wa.me/33639980001', $crawler->filter('tbody a[href*="wa.me"]')->attr('href'));

        $zoe = $this->person('ZOÉ');
        self::assertSame('+33639980001', $zoe->getPhone());
        $this->save('/personnes/'.$zoe->getId(), ['phone' => '']);
        self::assertNull($this->person('ZOÉ')->getPhone());
    }

    public function testRecevoirLesMessagesParEmail(): void
    {
        $this->save('/personnes/nouvelle', ['name' => 'Zoé', 'channel' => 'email']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'adresse e-mail pour que cette personne reçoive les messages');

        $this->save('/personnes/nouvelle', ['name' => 'Zoé', 'channel' => 'email', 'email' => 'zoe@example.org']);
        self::assertResponseRedirects('/personnes');
        $zoe = $this->person('ZOÉ');
        self::assertTrue($zoe->receivesByEmail());
        self::assertFalse($zoe->isAdmin(), 'une adresse e-mail ne donne pas accès à germ');
        $crawler = $this->client->request('GET', '/personnes/'.$zoe->getId());
        self::assertSame('email', $crawler->filter('input[name=channel][checked]')->attr('value'));
    }

    public function testDeuxPersonnesNePeuventPasAvoirLeMemeNom(): void
    {
        $this->save('/personnes/nouvelle', ['name' => 'Félix', 'last_name' => 'Morel', 'alias' => 'Féfé, Félix M., Félix Morel']);
        // Le prénom est pris : le nom du planning prend l'initiale du nom de famille.
        $this->save('/personnes/nouvelle', ['name' => 'fefe', 'last_name' => 'Durand']);
        self::assertResponseRedirects('/personnes');
        self::assertSame('Fefe Durand', $this->person('FEFE D.')->getFullName());
        // L'initiale aussi : le nom entier.
        $this->save('/personnes/nouvelle', ['name' => 'Fefe', 'last_name' => 'Dupuis']);
        self::assertNotNull($this->person('FEFE DUPUIS'));
        // Tout est pris : refusé.
        $this->save('/personnes/nouvelle', ['name' => 'Félix', 'last_name' => 'Morel']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'désigne déjà FÉLIX');
        self::assertSame(3, $this->em->getRepository(\App\Entity\Person::class)->count([]));
    }

    public function testLePrenomEtLeNomDeFamilleSontObligatoires(): void
    {
        $this->save('/personnes/nouvelle', ['name' => 'Zoé', 'last_name' => ' ']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'Indiquez le nom de famille.');
        $this->save('/personnes/nouvelle', ['name' => '', 'last_name' => 'Garnier']);
        self::assertSelectorTextContains('.is-error', 'Indiquez le prénom.');

        // Une fiche venue du Google Sheet est à compléter : son nom propose le prénom.
        $this->em->persist(new \App\Entity\Person('ROSE'));
        $this->em->flush();
        $rose = $this->person('ROSE');
        $crawler = $this->client->request('GET', '/personnes');
        self::assertSelectorTextContains('tbody', 'à compléter');
        $crawler = $this->client->request('GET', '/personnes/'.$rose->getId());
        self::assertInputValueSame('first_name', 'Rose');
        self::assertInputValueSame('last_name', '');
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['last_name' => 'Leclerc']));
        self::assertResponseRedirects('/personnes');
        $this->em->clear();
        $rose = $this->person('ROSE');
        self::assertSame('Rose Leclerc', $rose->getFullName());
        self::assertSame([], $rose->getAlias(), 'le nom du planning ne change pas');
        $this->client->request('GET', '/personnes?name=lecl');
        self::assertSelectorTextContains('tbody', 'Rose Leclerc');
    }

    public function testAjouterUnePersonneRattacheLesNomsInconnus(): void
    {
        $this->sync();
        static::getContainer()->get(FauxSheets::class)->type(self::SHEET, 'D8', "HUGO\nZOÉ");
        $this->sync();
        self::assertSame(1, $this->em->getRepository(\App\Entity\Assignment::class)->count(['person' => null]));

        $this->save('/personnes/nouvelle', ['name' => 'Zoé']);

        self::assertSame(0, $this->em->getRepository(\App\Entity\Assignment::class)->count(['person' => null]));
    }

    public function testUnNouveauPosteImporteSaLigneEtSesPersonnes(): void
    {
        $this->sync();
        self::assertSame([], $this->person('ALINE')->getRoles());

        $this->save('/postes/nouveau', ['label' => 'Entretien', 'sheet_label' => 'Entretien', 'slots' => '3']);
        self::assertResponseRedirects('/postes');
        $report = $this->sync();

        self::assertSame([], $report->alerts);
        self::assertSame([], $report->changes);
        self::assertTrue($this->person('ALINE')->canTakeDuty($this->duty('entretien')));
        $crawler = $this->client->request('GET', '/planning');
        // Trois places pour l'entretien dans la première semaine.
        $maintenance = $crawler->filter('.g-week')->first()->filter('.g-duties > div')->reduce(fn ($d) => 'Entretien' === $d->filter('dt')->text());
        self::assertCount(3, $maintenance->filter('.g-chip'));
        self::assertStringContainsString('Cécile', $maintenance->text());
    }

    public function testModifierEtSupprimerUnPoste(): void
    {
        $this->sync();
        $soundDuty = $this->duty('sonorisation');
        $this->save('/postes/'.$soundDuty->getId(), ['label' => 'Son', 'slots' => '3']);
        self::assertResponseRedirects('/postes');
        self::assertSame('Son', $this->duty('sonorisation')->getLabel());
        self::assertSame('Son', $this->person('IRIS')->getRoles()[0]->getLabel(), 'Le rôle est renommé, Iris le garde.');
        // La ligne est relue sans rien changer au planning.
        self::assertSame([], $this->sync()->changes);

        $id = $soundDuty->getId();
        $crawler = $this->client->request('GET', '/postes/'.$id);
        $this->client->submit($crawler->selectButton('Supprimer')->form());
        self::assertResponseRedirects('/postes');
        $this->em->clear();
        self::assertNull($this->duty('sonorisation'));
        self::assertSame(0, $this->em->getRepository(\App\Entity\Assignment::class)->count(['duty' => $id]));
        self::assertNotNull($this->person('IRIS'));
        $this->sync();
        $this->client->request('GET', '/planning');
        self::assertResponseIsSuccessful();
    }

    public function testReunirDeuxPostesRelitLaCasePartagee(): void
    {
        $this->sync();
        $crawler = $this->client->request('GET', '/postes/'.$this->duty('video')->getId());
        $this->client->submit($crawler->selectButton('Supprimer')->form());
        $this->save('/postes/'.$this->duty('diaporama')->getId(), ['slots' => '2']);
        self::assertResponseRedirects('/postes');
        $this->sync();

        // Félix et Gaspard, Hugo, Gaspard et Félix.
        self::assertSame(5, $this->em->getRepository(\App\Entity\Assignment::class)->count(['duty' => $this->duty('diaporama')]));
    }

    public function testDeuxPostesNePeuventPasLireLaMemeLigne(): void
    {
        $this->save('/postes/nouveau', ['label' => 'Vidéo', 'sheet_label' => 'DIAPORAMAS PROD. VIDÉO', 'slots' => '1']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'déjà celle du poste « Diaporama »');
    }
}
