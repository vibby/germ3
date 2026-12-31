<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Synchronisation\Synchroniseur;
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
        $this->client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
    }

    /** « nom » est le prénom ; sans nom de famille donné, la fiche s'appelle « Test ». */
    private function enregistrer(string $adresse, array $champs): void
    {
        if (str_starts_with($adresse, '/personnes/')) {
            if (isset($champs['nom'])) {
                $champs['prenom'] = $champs['nom'];
                unset($champs['nom']);
            }
            $champs += ['nom_de_famille' => 'Test'];
        }
        $crawler = $this->client->request('GET', $adresse);
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), $champs);
    }

    private function personne(string $nom): ?\App\Entity\Person
    {
        return $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => $nom]);
    }

    private function poste(string $cle): ?\App\Entity\Duty
    {
        return $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => $cle]);
    }

    private function synchroniser(): \App\Planning\Synchronisation\Rapport
    {
        $trimestre = $this->em->getRepository(\App\Entity\Quarter::class)->findOneBy([]);
        if (null === $trimestre) {
            static::getContainer()->get(FauxSheets::class)->fichiers[self::SHEET] = FauxSheets::planning();
            $trimestre = new \App\Entity\Quarter('T1', self::SHEET);
            $this->em->persist($trimestre);
            $this->connaitreLesBenevoles($this->em);
            $this->em->flush();
        }

        return static::getContainer()->get(Synchroniseur::class)->tirer($trimestre);
    }

    public function testCycleDeVieDUnePersonne(): void
    {
        $sono = (string) $this->poste('sonorisation')->getRole()->getId();
        $this->enregistrer('/personnes/nouvelle', ['nom' => 'zoé', 'alias' => 'Zozo, zo', 'roles' => [1 => $sono]]); // Diaporama, Sonorisation, Vidéo
        self::assertResponseRedirects('/personnes');
        $this->client->followRedirect();
        self::assertSelectorTextContains('tbody', 'Zoé');
        self::assertSelectorTextContains('tbody', 'Sonorisation');

        $zoe = $this->personne('ZOÉ');
        self::assertSame(['ZOZO', 'ZO'], $zoe->getAlias());
        $formulaire = $this->client->request('GET', '/personnes/'.$zoe->getId())->selectButton('Enregistrer')->form(['prenom' => 'Zélie', 'nom_de_famille' => 'Test', 'alias' => '']);
        self::assertTrue($formulaire['roles'][1]->hasValue());
        $formulaire['roles'][1]->untick();
        $this->client->submit($formulaire);
        self::assertResponseRedirects('/personnes');
        $zoe = $this->personne('ZÉLIE');
        self::assertSame(['ZOÉ'], $zoe->getAlias());
        self::assertSame([], $zoe->getRoles());

        $crawler = $this->client->request('GET', '/personnes/'.$zoe->getId());
        $this->client->submit($crawler->selectButton('Supprimer')->form());
        self::assertResponseRedirects('/personnes');
        self::assertSame(0, $this->em->getRepository(\App\Entity\Person::class)->count([]));
    }

    public function testTelephoneEtLienWhatsapp(): void
    {
        $this->enregistrer('/personnes/nouvelle', ['nom' => 'Zoé', 'telephone' => '06 39 98']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-erreur', 'numéro de téléphone');
        self::assertInputValueSame('telephone', '06 39 98');

        $this->enregistrer('/personnes/nouvelle', ['nom' => 'Zoé', 'telephone' => '06.39.98.00.01']);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('tbody', '06 39 98 00 01');
        self::assertSame('https://wa.me/33639980001', $crawler->filter('tbody a[href*="wa.me"]')->attr('href'));

        $zoe = $this->personne('ZOÉ');
        self::assertSame('+33639980001', $zoe->getPhone());
        $this->enregistrer('/personnes/'.$zoe->getId(), ['telephone' => '']);
        self::assertNull($this->personne('ZOÉ')->getPhone());
    }

    public function testRecevoirLesMessagesParEmail(): void
    {
        $this->enregistrer('/personnes/nouvelle', ['nom' => 'Zoé', 'canal' => 'email']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-erreur', 'adresse e-mail pour que cette personne reçoive les messages');

        $this->enregistrer('/personnes/nouvelle', ['nom' => 'Zoé', 'canal' => 'email', 'email' => 'zoe@example.org']);
        self::assertResponseRedirects('/personnes');
        $zoe = $this->personne('ZOÉ');
        self::assertTrue($zoe->receivesByEmail());
        self::assertFalse($zoe->isAdmin(), 'une adresse e-mail ne donne pas accès à germ');
        $crawler = $this->client->request('GET', '/personnes/'.$zoe->getId());
        self::assertSame('email', $crawler->filter('input[name=canal][checked]')->attr('value'));
    }

    public function testDeuxPersonnesNePeuventPasAvoirLeMemeNom(): void
    {
        $this->enregistrer('/personnes/nouvelle', ['nom' => 'Félix', 'nom_de_famille' => 'Morel', 'alias' => 'Féfé, Félix M., Félix Morel']);
        // Le prénom est pris : le nom du planning prend l'initiale du nom de famille.
        $this->enregistrer('/personnes/nouvelle', ['nom' => 'fefe', 'nom_de_famille' => 'Durand']);
        self::assertResponseRedirects('/personnes');
        self::assertSame('Fefe Durand', $this->personne('FEFE D.')->getFullName());
        // L'initiale aussi : le nom entier.
        $this->enregistrer('/personnes/nouvelle', ['nom' => 'Fefe', 'nom_de_famille' => 'Dupuis']);
        self::assertNotNull($this->personne('FEFE DUPUIS'));
        // Tout est pris : refusé.
        $this->enregistrer('/personnes/nouvelle', ['nom' => 'Félix', 'nom_de_famille' => 'Morel']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-erreur', 'désigne déjà FÉLIX');
        self::assertSame(3, $this->em->getRepository(\App\Entity\Person::class)->count([]));
    }

    public function testLePrenomEtLeNomDeFamilleSontObligatoires(): void
    {
        $this->enregistrer('/personnes/nouvelle', ['nom' => 'Zoé', 'nom_de_famille' => ' ']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-erreur', 'Indiquez le nom de famille.');
        $this->enregistrer('/personnes/nouvelle', ['nom' => '', 'nom_de_famille' => 'Garnier']);
        self::assertSelectorTextContains('.is-erreur', 'Indiquez le prénom.');

        // Une fiche venue du Google Sheet est à compléter : son nom propose le prénom.
        $this->em->persist(new \App\Entity\Person('ROSE'));
        $this->em->flush();
        $rose = $this->personne('ROSE');
        $crawler = $this->client->request('GET', '/personnes');
        self::assertSelectorTextContains('tbody', 'à compléter');
        $crawler = $this->client->request('GET', '/personnes/'.$rose->getId());
        self::assertInputValueSame('prenom', 'Rose');
        self::assertInputValueSame('nom_de_famille', '');
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['nom_de_famille' => 'Leclerc']));
        self::assertResponseRedirects('/personnes');
        $this->em->clear();
        $rose = $this->personne('ROSE');
        self::assertSame('Rose Leclerc', $rose->getFullName());
        self::assertSame([], $rose->getAlias(), 'le nom du planning ne change pas');
        $this->client->request('GET', '/personnes?nom=lecl');
        self::assertSelectorTextContains('tbody', 'Rose Leclerc');
    }

    public function testAjouterUnePersonneRattacheLesNomsInconnus(): void
    {
        $this->synchroniser();
        static::getContainer()->get(FauxSheets::class)->taper(self::SHEET, 'D8', "HUGO\nZOÉ");
        $this->synchroniser();
        self::assertSame(1, $this->em->getRepository(\App\Entity\Assignment::class)->count(['person' => null]));

        $this->enregistrer('/personnes/nouvelle', ['nom' => 'Zoé']);

        self::assertSame(0, $this->em->getRepository(\App\Entity\Assignment::class)->count(['person' => null]));
    }

    public function testUnNouveauPosteImporteSaLigneEtSesPersonnes(): void
    {
        $this->synchroniser();
        self::assertSame([], $this->personne('ALINE')->getRoles());

        $this->enregistrer('/postes/nouveau', ['libelle' => 'Entretien', 'libelle_sheet' => 'Entretien', 'places' => '3']);
        self::assertResponseRedirects('/postes');
        $rapport = $this->synchroniser();

        self::assertSame([], $rapport->alertes);
        self::assertSame([], $rapport->changements);
        self::assertTrue($this->personne('ALINE')->canTakeDuty($this->poste('entretien')));
        $crawler = $this->client->request('GET', '/planning');
        // Trois places pour l'entretien dans la première semaine.
        $entretien = $crawler->filter('.g-semaine')->first()->filter('.g-postes > div')->reduce(fn ($d) => 'Entretien' === $d->filter('dt')->text());
        self::assertCount(3, $entretien->filter('.g-chip'));
        self::assertStringContainsString('Cécile', $entretien->text());
    }

    public function testModifierEtSupprimerUnPoste(): void
    {
        $this->synchroniser();
        $sono = $this->poste('sonorisation');
        $this->enregistrer('/postes/'.$sono->getId(), ['libelle' => 'Son', 'places' => '3']);
        self::assertResponseRedirects('/postes');
        self::assertSame('Son', $this->poste('sonorisation')->getLabel());
        self::assertSame('Son', $this->personne('IRIS')->getRoles()[0]->getLabel(), 'Le rôle est renommé, Iris le garde.');
        // La ligne est relue sans rien changer au planning.
        self::assertSame([], $this->synchroniser()->changements);

        $id = $sono->getId();
        $crawler = $this->client->request('GET', '/postes/'.$id);
        $this->client->submit($crawler->selectButton('Supprimer')->form());
        self::assertResponseRedirects('/postes');
        $this->em->clear();
        self::assertNull($this->poste('sonorisation'));
        self::assertSame(0, $this->em->getRepository(\App\Entity\Assignment::class)->count(['duty' => $id]));
        self::assertNotNull($this->personne('IRIS'));
        $this->synchroniser();
        $this->client->request('GET', '/planning');
        self::assertResponseIsSuccessful();
    }

    public function testReunirDeuxPostesRelitLaCasePartagee(): void
    {
        $this->synchroniser();
        $crawler = $this->client->request('GET', '/postes/'.$this->poste('video')->getId());
        $this->client->submit($crawler->selectButton('Supprimer')->form());
        $this->enregistrer('/postes/'.$this->poste('diaporama')->getId(), ['places' => '2']);
        self::assertResponseRedirects('/postes');
        $this->synchroniser();

        // Félix et Gaspard, Hugo, Gaspard et Félix.
        self::assertSame(5, $this->em->getRepository(\App\Entity\Assignment::class)->count(['duty' => $this->poste('diaporama')]));
    }

    public function testDeuxPostesNePeuventPasLireLaMemeLigne(): void
    {
        $this->enregistrer('/postes/nouveau', ['libelle' => 'Vidéo', 'libelle_sheet' => 'DIAPORAMAS PROD. VIDÉO', 'places' => '1']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-erreur', 'déjà celle du poste « Diaporama »');
    }
}
