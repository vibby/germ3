<?php

namespace App\Tests\Controller;

use App\Entity\Affectation;
use App\Entity\Personne;
use App\Entity\Role;
use App\Entity\Trimestre;
use App\Planning\Synchronisation\Synchroniseur;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PersonnesEtRolesTest extends WebTestCase
{
    use BaseVide;
    use Connexion;

    private const SHEET = 'sheet-de-test-0000000000';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::connecter(static::createClient());
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
    }

    private function enregistrer(string $adresse, array $champs): void
    {
        $crawler = $this->client->request('GET', $adresse);
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), $champs);
    }

    private function personne(string $nom): ?Personne
    {
        return $this->em->getRepository(Personne::class)->findOneBy(['nom' => $nom]);
    }

    private function role(string $cle): ?Role
    {
        return $this->em->getRepository(Role::class)->findOneBy(['cle' => $cle]);
    }

    private function synchroniser(): \App\Planning\Synchronisation\Rapport
    {
        $trimestre = $this->em->getRepository(Trimestre::class)->findOneBy([]);
        if (null === $trimestre) {
            static::getContainer()->get(FauxSheets::class)->fichiers[self::SHEET] = FauxSheets::planning();
            $trimestre = new Trimestre('T1', self::SHEET);
            $this->em->persist($trimestre);
            $this->em->flush();
        }

        return static::getContainer()->get(Synchroniseur::class)->tirer($trimestre);
    }

    public function testCycleDeVieDUnePersonne(): void
    {
        $sono = (string) $this->role('sonorisation')->getId();
        $this->enregistrer('/personnes/nouvelle', ['nom' => 'zoé', 'alias' => 'Zozo, zo', 'roles' => [$sono]]);
        self::assertResponseRedirects('/personnes');
        $this->client->followRedirect();
        self::assertSelectorTextContains('tbody', 'Zoé');
        self::assertSelectorTextContains('tbody', 'Sonorisation');

        $zoe = $this->personne('ZOÉ');
        self::assertSame(['ZOZO', 'ZO'], $zoe->getAlias());
        $formulaire = $this->client->request('GET', '/personnes/'.$zoe->getId())->selectButton('Enregistrer')->form(['nom' => 'Zélie', 'alias' => '']);
        self::assertTrue($formulaire['roles'][0]->hasValue());
        $formulaire['roles'][0]->untick();
        $this->client->submit($formulaire);
        self::assertResponseRedirects('/personnes');
        $zoe = $this->personne('ZÉLIE');
        self::assertSame(['ZOÉ'], $zoe->getAlias());
        self::assertSame([], $zoe->getRoles());

        $crawler = $this->client->request('GET', '/personnes/'.$zoe->getId());
        $this->client->submit($crawler->selectButton('Supprimer')->form());
        self::assertResponseRedirects('/personnes');
        self::assertSame(0, $this->em->getRepository(Personne::class)->count([]));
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
        self::assertSame('+33639980001', $zoe->getTelephone());
        $this->enregistrer('/personnes/'.$zoe->getId(), ['telephone' => '']);
        self::assertNull($this->personne('ZOÉ')->getTelephone());
    }

    public function testDeuxPersonnesNePeuventPasAvoirLeMemeNom(): void
    {
        $this->enregistrer('/personnes/nouvelle', ['nom' => 'Félix', 'alias' => 'Féfé']);
        $this->enregistrer('/personnes/nouvelle', ['nom' => 'fefe']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-erreur', 'désigne déjà FÉLIX');
        self::assertSame(1, $this->em->getRepository(Personne::class)->count([]));
    }

    public function testAjouterUnePersonneRattacheLesNomsInconnus(): void
    {
        $this->synchroniser();
        static::getContainer()->get(FauxSheets::class)->taper(self::SHEET, 'D8', "HUGO\nZOÉ");
        $this->synchroniser();
        self::assertSame(1, $this->em->getRepository(Affectation::class)->count(['personne' => null]));

        $this->enregistrer('/personnes/nouvelle', ['nom' => 'Zoé']);

        self::assertSame(0, $this->em->getRepository(Affectation::class)->count(['personne' => null]));
    }

    public function testUnNouveauRoleImporteSaLigneEtSesPersonnes(): void
    {
        $this->synchroniser();
        self::assertNull($this->personne('ALINE'));

        $this->enregistrer('/roles/nouveau', ['libelle' => 'Entretien', 'libelle_sheet' => 'Entretien', 'places' => '3']);
        self::assertResponseRedirects('/roles');
        $rapport = $this->synchroniser();

        self::assertSame([], $rapport->alertes);
        self::assertSame([], $rapport->changements);
        self::assertTrue($this->personne('ALINE')->aLeRole($this->role('entretien')));
        $crawler = $this->client->request('GET', '/planning');
        self::assertSelectorTextContains('thead', 'Entretien 3');
        self::assertStringContainsString('Cécile', $crawler->filter('tbody tr')->first()->text());
    }

    public function testModifierEtSupprimerUnRole(): void
    {
        $this->synchroniser();
        $sono = $this->role('sonorisation');
        $this->enregistrer('/roles/'.$sono->getId(), ['libelle' => 'Son', 'places' => '3']);
        self::assertResponseRedirects('/roles');
        self::assertSame('Son', $this->role('sonorisation')->getLibelle());
        // La ligne est relue sans rien changer au planning.
        self::assertSame([], $this->synchroniser()->changements);

        $id = $sono->getId();
        $crawler = $this->client->request('GET', '/roles/'.$id);
        $this->client->submit($crawler->selectButton('Supprimer')->form());
        self::assertResponseRedirects('/roles');
        $this->em->clear();
        self::assertNull($this->role('sonorisation'));
        self::assertSame(0, $this->em->getRepository(Affectation::class)->count(['role' => $id]));
        self::assertNotNull($this->personne('IRIS'));
        $this->synchroniser();
        $this->client->request('GET', '/planning');
        self::assertResponseIsSuccessful();
    }

    public function testReunirDeuxRolesRelitLaCasePartagee(): void
    {
        $this->synchroniser();
        $crawler = $this->client->request('GET', '/roles/'.$this->role('video')->getId());
        $this->client->submit($crawler->selectButton('Supprimer')->form());
        $this->enregistrer('/roles/'.$this->role('diaporama')->getId(), ['places' => '2']);
        self::assertResponseRedirects('/roles');
        $this->synchroniser();

        // Félix et Gaspard, Hugo, Gaspard et Félix.
        self::assertSame(5, $this->em->getRepository(Affectation::class)->count(['role' => $this->role('diaporama')]));
    }

    public function testDeuxRolesNePeuventPasLireLaMemeLigne(): void
    {
        $this->enregistrer('/roles/nouveau', ['libelle' => 'Vidéo', 'libelle_sheet' => 'DIAPORAMAS PROD. VIDÉO', 'places' => '1']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-erreur', 'déjà celle du rôle « Diaporama »');
    }
}
