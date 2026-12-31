<?php

namespace App\Tests\Controller;

use App\Entity\Person;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class PlanningControllerTest extends WebTestCase
{
    use BaseVide;
    use Connexion;
    use ClockSensitiveTrait;

    private const ADRESSE = 'https://docs.google.com/spreadsheets/d/sheet-de-test-0000000000/edit#gid=0';

    private function connecte(): KernelBrowser
    {
        $client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        // Garde le même conteneur, donc le même faux Sheet, d'une requête à l'autre.
        $client->disableReboot();
        $this->viderLaBase(static::getContainer()->get(EntityManagerInterface::class));
        $this->connaitreLesBenevoles(static::getContainer()->get(EntityManagerInterface::class));
        static::getContainer()->get(FauxSheets::class)->fichiers['sheet-de-test-0000000000'] = FauxSheets::planning();

        return $client;
    }

    public function testAccueilDemandeUneConnexion(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $client->request('GET', '/planning');

        self::assertResponseRedirects('/connexion');
    }

    public function testSansTrimestreOnProposeDeRelierUnSheet(): void
    {
        $client = $this->connecte();
        $client->request('GET', '/planning');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Planning');
        self::assertSelectorTextContains('main', 'Relier un Google Sheet');
    }

    public function testRelierUnSheetImporteEtAfficheLePlanning(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form([
            'libelle' => 'Janvier – mars 2027',
            'adresse' => self::ADRESSE,
        ]));
        self::assertResponseRedirects();
        $crawler = $client->followRedirect();

        self::assertSelectorTextContains('h1', 'Janvier – mars 2027');
        self::assertSelectorTextContains('.g-flash', 'Planning importé');
        self::assertCount(3, $crawler->filter('.g-semaine'));
        $premiere = $crawler->filter('.g-semaine')->first()->text();
        self::assertStringContainsString('Semaine du 2 janvier 2027', $premiere);
        // Vue synthétique : seule la prochaine semaine est dépliée, sans tableau à faire défiler.
        self::assertCount(1, $crawler->filter('.g-semaine[open]'));
        self::assertStringContainsString('Semaine du 2 janvier 2027', $crawler->filter('.g-semaine[open] summary')->text());
        self::assertCount(0, $crawler->filter('.g-defile table'));
        self::assertStringContainsString('Iris', $premiere);
        self::assertStringContainsString('Gaspard', $premiere);
        // Le 9 janvier, une seule personne en projection : une place non pourvue.
        self::assertStringContainsString('Non pourvu', $crawler->filter('.g-semaine')->eq(1)->text());
        self::assertSelectorTextNotContains('.g-semaines dt', 'Programme');
    }

    public function testSynchroniserReprendLesModificationsDuSheet(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['libelle' => 'T1', 'adresse' => self::ADRESSE]));
        $crawler = $client->followRedirect();

        static::getContainer()->get(FauxSheets::class)->taper('sheet-de-test-0000000000', 'D8', "HUGO\nZOÉ");
        $client->submit($crawler->selectButton('Synchroniser')->form());
        $crawler = $client->followRedirect();

        self::assertSelectorTextContains('.g-flash', '1 changement(s) repris du Google Sheet. 1 point(s) à vérifier.');
        self::assertStringContainsString('« ZOÉ » ne correspond à personne', $crawler->filter('section')->text());

        $client->submit($crawler->selectButton('Créer Zoé')->form());
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'ZOÉ est maintenant dans la liste');
        self::assertStringContainsString('Zoé', $crawler->filter('.g-semaine')->eq(1)->text());
        self::assertSame(0, $crawler->filter('#a-traiter')->count());
    }

    public function testCreerSansLeRoleGardeLaPlaceSansLeSignaler(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['libelle' => 'T1', 'adresse' => self::ADRESSE]));
        $crawler = $client->followRedirect();
        static::getContainer()->get(FauxSheets::class)->taper('sheet-de-test-0000000000', 'D8', "HUGO\nZOÉ");
        $client->submit($crawler->selectButton('Synchroniser')->form());
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Lui donner le rôle Vidéo, qu’elle soit créée ou associée', $crawler->filter('[data-inconnu]')->text());

        $formulaire = $crawler->selectButton('Créer Zoé')->form();
        $formulaire['avec_postes']->untick();
        $client->submit($formulaire);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'ZOÉ est maintenant dans la liste');
        self::assertSame(0, $crawler->filter('#a-traiter')->count());
        $zoe = static::getContainer()->get(EntityManagerInterface::class)->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'ZOÉ']);
        self::assertCount(0, $zoe->getRoles());
    }

    public function testAssocierUnNomInconnuAUnePersonneExistante(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['libelle' => 'T1', 'adresse' => self::ADRESSE]));
        $crawler = $client->followRedirect();
        $sheets = static::getContainer()->get(FauxSheets::class);
        // Une faute de frappe : Karl, qui ne faisait que la sono.
        $sheets->taper('sheet-de-test-0000000000', 'D8', "HUGO\nKARLL");
        $client->submit($crawler->selectButton('Synchroniser')->form());
        $crawler = $client->followRedirect();

        // La personne au nom le plus proche est déjà choisie.
        self::assertSame('Karl', $crawler->filter('select[name=personne] option[selected]')->text());
        $formulaire = $crawler->selectButton('Associer')->form();
        $client->submit($formulaire);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.g-flash', '« KARLL » est maintenant reconnu comme KARL');
        self::assertSame(0, $crawler->filter('#a-traiter')->count());

        $karl = static::getContainer()->get(EntityManagerInterface::class)->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'KARL']);
        self::assertSame(['KARLL'], $karl->getAlias());
        self::assertCount(2, $karl->getRoles());

        // Le même formulaire renvoyé ne fait rien.
        $client->submit($formulaire);
        $client->followRedirect();
        self::assertSelectorTextContains('.is-erreur', 'n’est plus un nom inconnu');

        // La synchronisation suivante le reconnaît ailleurs.
        $sheets->taper('sheet-de-test-0000000000', 'C9', "IRIS\nKARLL");
        $client->submit($client->request('GET', '/planning')->selectButton('Synchroniser')->form());
        self::assertSame(0, $client->followRedirect()->filter('#a-traiter')->count());
    }

    public function testDeuxSheetsSurLesMemesDatesSontRefuses(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['libelle' => 'T1', 'adresse' => self::ADRESSE]));
        static::getContainer()->get(FauxSheets::class)->fichiers['copie-du-sheet-00000000'] = FauxSheets::planning();

        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['libelle' => 'Copie', 'adresse' => 'https://docs.google.com/spreadsheets/d/copie-du-sheet-00000000/edit']));
        $client->followRedirect();
        self::assertSelectorTextContains('.is-erreur', 'Ce Google Sheet n’est pas relié : ses dates (dont le samedi 2 janv.) sont déjà celles du trimestre « T1 »');
        self::assertSame(1, static::getContainer()->get(EntityManagerInterface::class)->getRepository(\App\Entity\Quarter::class)->count([]));
    }

    public function testGarderCommeTexteCeQuiNEstPasUnePersonne(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['libelle' => 'T1', 'adresse' => self::ADRESSE]));
        $crawler = $client->followRedirect();
        $sheets = static::getContainer()->get(FauxSheets::class);
        $sheets->taper('sheet-de-test-0000000000', 'D8', "HUGO\nREUNION");
        $client->submit($crawler->selectButton('Synchroniser')->form());
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains("section[aria-labelledby=a-traiter]", "« REUNION »");

        $client->submit($crawler->selectButton('Garder comme texte')->form());
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.g-flash', '« REUNION » est gardé comme texte');
        self::assertSame(0, $crawler->filter('#a-traiter')->count());
        self::assertNull(static::getContainer()->get(EntityManagerInterface::class)->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'REUNION']));
        self::assertSame(['REUNION'], $crawler->filter('.g-chip.is-note > span:first-child')->each(fn ($c) => $c->text()));

        // Il reste un texte aux imports suivants, même quand sa case change.
        $sheets->taper('sheet-de-test-0000000000', 'D8', "HUGO\nRéunion");
        $client->submit($crawler->selectButton('Synchroniser')->form());
        $crawler = $client->followRedirect();
        self::assertSame(0, $crawler->filter('#a-traiter')->count());
        self::assertSame(['Réunion'], $crawler->filter('.g-chip.is-note > span:first-child')->each(fn ($c) => $c->text()));

        // Il figure dans les paramètres, où on peut le retirer.
        $crawler = $client->request('GET', '/parametres');
        self::assertSelectorTextContains('[aria-labelledby=textes] textarea', 'REUNION');
        $client->submit($crawler->selectButton('Enregistrer les textes')->form(['textes' => "Baptême\n\n"]));
        $client->followRedirect();
        self::assertSelectorTextContains('textarea[name=textes]', 'Baptême');
    }

    public function testUnePersonneSansLePoste(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['libelle' => 'T1', 'adresse' => self::ADRESSE]));
        $crawler = $client->followRedirect();
        $sheets = static::getContainer()->get(FauxSheets::class);
        $gaspard = fn () => static::getContainer()->get(EntityManagerInterface::class)->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'GASPARD']);
        $synchroniser = function () use ($client) {
            $client->submit($client->request('GET', '/planning')->selectButton('Synchroniser')->form());

            return $client->followRedirect();
        };

        // Gaspard fait le diaporama et la vidéo, pas la sono : on le garde sans le poste.
        $sheets->taper('sheet-de-test-0000000000', 'D9', "JULES\nGASPARD");
        $crawler = $synchroniser();
        self::assertStringContainsString('Gaspard n’a pas le rôle Sonorisation (samedi 9 janv.)', $crawler->filter('section')->text());
        $client->submit($crawler->selectButton('Garder sans le rôle')->form());
        $crawler = $client->followRedirect();
        self::assertSame(0, $crawler->filter('#a-traiter')->count());
        self::assertStringContainsString('Gaspard', $crawler->filter('.g-semaine')->eq(1)->text());
        self::assertCount(2, $gaspard()->getRoles());
        self::assertSame(0, $synchroniser()->filter('#a-traiter')->count());

        // Une nouvelle place est signalée ; cette fois on lui ajoute le poste.
        $sheets->taper('sheet-de-test-0000000000', 'C9', "IRIS\nGASPARD");
        $client->submit($synchroniser()->selectButton('Lui ajouter le rôle')->form());
        self::assertSame(0, $client->followRedirect()->filter('#a-traiter')->count());
        self::assertCount(3, $gaspard()->getRoles());

        // Associer un nom inconnu sans donner le poste.
        $sheets->taper('sheet-de-test-0000000000', 'D8', "HUGO\nIRISS");
        $formulaire = $synchroniser()->selectButton('Associer')->form();
        $formulaire['avec_postes']->untick();
        $client->submit($formulaire);
        self::assertSame(0, $client->followRedirect()->filter('#a-traiter')->count());
        $iris = static::getContainer()->get(EntityManagerInterface::class)->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        self::assertCount(1, $iris->getRoles());
    }

    public function testPreparerLeTrimestreSuivant(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['libelle' => 'T1', 'adresse' => self::ADRESSE]));
        // Trop tôt : le trimestre d'avril commence dans plus de deux mois.
        self::mockTime('2027-01-31 12:00');
        $client->followRedirect();
        self::assertSelectorTextNotContains('main', 'n’existe pas encore');
        // Les semaines passées ne sont pas affichées.
        self::assertSelectorNotExists('.g-semaine');
        self::assertSelectorTextContains('main', '3 semaines passées, non affichées.');
        self::mockTime('2027-01-10 12:00');
        $crawler = $client->request('GET', '/planning');
        self::assertSame(['Semaine du 9 janvier 2027', 'Semaine du 16 janvier 2027'], $crawler->filter('.g-semaine__date')->each(fn ($d) => $d->text()));
        self::mockTime('2027-01-31 12:00');

        self::mockTime('2027-02-01 12:00');
        $crawler = $client->request('GET', '/planning');
        $client->submit($crawler->selectButton('Préparer avril – juin 2027')->form());
        $crawler = $client->followRedirect();

        self::assertSelectorTextContains('h1', 'Avril – juin 2027');
        self::assertSelectorTextContains('.g-flash', 'est prêt');
        self::assertStringContainsString('Semaine du 3 avril 2027', $crawler->filter('.g-semaine')->first()->text());
        self::assertSelectorTextNotContains('main', 'Préparer juillet');
        // Le lien vers un trimestre déjà créé reste affiché.
        $client->request('GET', '/planning?trimestre=1');
        self::assertSelectorTextContains('main', 'Trimestre suivant : Avril – juin 2027');
    }

    public function testReprendreLeTrimestreDAvantDepuisLaPageTrimestres(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        self::assertSelectorNotExists('button:contains("Reprendre")');
        $client->submit($crawler->selectButton('Relier et importer')->form(['libelle' => 'T1', 'adresse' => self::ADRESSE]));

        $generateur = static::getContainer()->get(GenerateurTrimestre::class);
        $prochain = $generateur->prochainePeriode();
        $crawler = $client->request('GET', '/trimestres');
        self::assertSelectorTextNotContains('main', '« Préparer »');
        if (null === $generateur->trimestreDe($prochain->precedent())) {
            self::assertSelectorNotExists('button:contains("Reprendre")');

            return;
        }
        // Le trimestre relié précède le prochain : le nouveau Sheet peut reprendre le sien.
        $client->submit($crawler->selectButton('Reprendre t1')->form());
        $client->followRedirect();
        self::assertSelectorTextContains('h1', $prochain->libelle());
        self::assertSelectorTextContains('.g-flash', 'est prêt');
    }

    public function testCreerUnSheetViergePuisLeRemplir(): void
    {
        $client = $this->connecte();
        $prochain = static::getContainer()->get(GenerateurTrimestre::class)->prochainePeriode();
        $crawler = $client->request('GET', '/trimestres');
        $formulaire = $crawler->selectButton('Créer un Google Sheet vierge')->form();
        $client->submit($formulaire);
        $crawler = $client->followRedirect();

        self::assertSelectorTextContains('h1', $prochain->libelle());
        self::assertSelectorTextContains('.g-flash', 'est prêt');
        self::assertCount(\count($prochain->samedis()), $crawler->filter('.g-semaine'));

        // Iris et Jules sont connus de germ, mais pas encore pour la sono.
        $sheets = static::getContainer()->get(FauxSheets::class);
        $sheets->taper((string) array_key_first($sheets->noms), 'C9', "IRIS\nJULES");
        $client->submit($crawler->selectButton('Synchroniser')->form());
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Iris', $crawler->filter('.g-semaine')->first()->text());
        self::assertSelectorTextContains('section[aria-labelledby=a-traiter]', 'Iris n’a pas le rôle Sonorisation');

        // Le même formulaire renvoyé ne crée pas un deuxième fichier.
        $client->submit($formulaire);
        $client->followRedirect();
        self::assertSelectorTextContains('.g-flash.is-erreur', 'a déjà un Google Sheet');
        self::assertCount(1, $sheets->noms);
    }

    public function testLesDepartementsChoisisSontEcritsDansLeSheetVierge(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/parametres');
        $formulaire = $crawler->selectButton('Enregistrer les départements')->form();
        self::assertSame('LITURGIE', $formulaire['departements[LECTURE BIBLIQUE]']->getValue());
        $client->submit($formulaire, [
            'departements[SONORISATION]' => ' Multimédia ',
            'departements[LECTURE BIBLIQUE]' => '',
            'departements[MERCREDI 19H30]' => 'Prière',
        ]);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'Départements enregistrés');
        self::assertSame('MULTIMÉDIA', $crawler->selectButton('Enregistrer les départements')->form()['departements[SONORISATION]']->getValue());

        $crawler = $client->request('GET', '/trimestres');
        $prochain = static::getContainer()->get(GenerateurTrimestre::class)->prochainePeriode();
        $client->submit($crawler->selectButton('Créer un Google Sheet vierge')->form());

        $sheets = static::getContainer()->get(FauxSheets::class);
        $valeurs = $sheets->lire((string) array_key_first($sheets->noms));
        self::assertSame(['MULTIMÉDIA', 'SONORISATION'], [$valeurs[8][0], $valeurs[8][1]]);
        self::assertSame('CORPS PASTORAL', $valeurs[14][0]);
        self::assertArrayNotHasKey(0, $valeurs[15]);
        self::assertSame('PRIÈRE', $valeurs[24][0]);
    }

    public function testAdresseInvalideRefusee(): void
    {
        $client = $this->connecte();
        $crawler = $client->request('GET', '/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['libelle' => 'T1', 'adresse' => 'n’importe quoi']));
        $client->followRedirect();

        self::assertSelectorTextContains('.g-flash', 'choisissez le Google Sheet');
    }
}
