<?php

namespace App\Tests\Controller;

use App\Entity\Affectation;
use App\Entity\Alerte;
use App\Entity\Departement;
use App\Entity\Personne;
use App\Entity\Poste;
use App\Entity\Trimestre;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Security\Responsable;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** Responsables de département : ils ne remplissent que les postes de leur département. */
final class DepartementTest extends WebTestCase
{
    use BaseVide;
    use Connexion;
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Trimestre $trimestre;
    /** @var array<string, Poste> */
    private array $postes = [];

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        self::mockTime('2026-12-24 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        foreach ($this->em->getRepository(Poste::class)->findAll() as $poste) {
            $this->postes[$poste->getCle()] = $poste;
        }
        foreach (['IRIS' => 'sonorisation', 'JULES' => 'sonorisation', 'KARL' => 'sonorisation', 'FÉLIX' => 'diaporama', 'HUGO' => 'diaporama', 'OLGA' => 'diaporama'] as $nom => $cle) {
            $personne = new Personne($nom);
        $personne->identifier(mb_convert_case($personne->getNom(), \MB_CASE_TITLE), 'Test');
            $personne->setRoles([$this->postes[$cle]->getRole()]);
            $this->em->persist($personne);
        }
        $this->em->flush();
        $this->trimestre = $c->get(GenerateurTrimestre::class)->genererVierge(new PeriodeTrimestre(2027, 1));
    }

    /** Pauline, responsable du département Son, rattaché au poste sonorisation. */
    private function responsableDuSon(): Personne
    {
        $son = new Departement('Son');
        $this->em->persist($son);
        $this->em->find(Poste::class, $this->postes['sonorisation']->getId())->setDepartement($son);
        $pauline = new Personne('PAULINE');
        $pauline->identifier(mb_convert_case($pauline->getNom(), \MB_CASE_TITLE), 'Test');
        $pauline->setAdmin(true);
        $pauline->setEmail('pauline@example.org');
        $pauline->definirMotDePasse('empreinte-de-test');
        $pauline->setDepartement($son);
        $this->em->persist($pauline);
        $this->em->flush();

        return $pauline;
    }

    private function seConnecterComme(Personne $personne): void
    {
        $this->client->loginUser(Responsable::de($personne), 'main');
    }

    public function testUnSuperAdminGereLesDepartements(): void
    {
        self::connecter($this->client);
        $crawler = $this->client->request('GET', '/postes');
        self::assertSelectorTextContains('section[aria-labelledby="departements"]', 'Un responsable rattaché à un département');
        $this->client->submit($crawler->selectButton('Ajouter un département')->form(['nom' => '  Son   et vidéo ']));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.is-succes', '« Son et vidéo » est créé');
        // Un doublon, même sans accents ni majuscules, est refusé.
        $this->client->submit($crawler->selectButton('Ajouter un département')->form(['nom' => 'SON ET VIDEO']));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.is-erreur', 'existe déjà');
        self::assertSame(1, $this->em->getRepository(Departement::class)->count([]));
        $this->client->submit($crawler->selectButton('Renommer')->form(['nom' => 'Son']));
        $this->client->followRedirect();
        $son = $this->em->getRepository(Departement::class)->findOneBy([]);
        self::assertSame('Son', $son->getNom());

        // Le poste sonorisation rejoint le département.
        $sono = $this->postes['sonorisation'];
        $crawler = $this->client->request('GET', '/postes/'.$sono->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['departement' => (string) $son->getId()]));
        $crawler = $this->client->followRedirect();
        self::assertSame($son->getId(), $this->em->find(Poste::class, $sono->getId())->getDepartement()?->getId());
        self::assertSelectorTextContains('[data-departement="'.$son->getId().'"]', 'Sonorisation');

        // Iris, déjà admin, en devient responsable, depuis sa fiche.
        $iris = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'IRIS']);
        $iris->setAdmin(true);
        $iris->setEmail('iris@example.org');
        $iris->definirMotDePasse('empreinte-de-test');
        $this->em->flush();
        $crawler = $this->client->request('GET', '/personnes/'.$iris->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['departement' => (string) $son->getId()]));
        $this->client->followRedirect();
        $this->em->clear();
        $iris = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'IRIS']);
        self::assertSame('Son', $iris->getDepartement()?->getNom());
        self::assertFalse($iris->estSuperAdmin());

        // Supprimer le département ferait d'Iris une super admin : refusé.
        $crawler = $this->client->request('GET', '/postes');
        self::assertSelectorTextContains('[data-departement="'.$son->getId().'"]', 'Iris');
        $this->client->submit($crawler->filter('[data-departement="'.$son->getId().'"]')->selectButton('Supprimer')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-erreur', 'a encore 1 responsable(s)');
        self::assertSame(1, $this->em->getRepository(Departement::class)->count([]));

        // Sans responsable, il se supprime ; ses postes n'ont plus de département.
        $crawler = $this->client->request('GET', '/personnes/'.$iris->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['departement' => '0']));
        $this->em->clear();
        self::assertTrue($this->em->getRepository(Personne::class)->findOneBy(['nom' => 'IRIS'])->estSuperAdmin());
        $crawler = $this->client->request('GET', '/postes');
        $this->client->submit($crawler->filter('[data-departement="'.$son->getId().'"]')->selectButton('Supprimer')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-succes', 'est supprimé');
        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(Departement::class)->count([]));
        self::assertNull($this->em->find(Poste::class, $sono->getId())->getDepartement());
    }

    public function testUnResponsableDeDepartementNeRemplitQueSesPostes(): void
    {
        $this->seConnecterComme($this->responsableDuSon());
        $crawler = $this->client->request('GET', '/planning');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Département Son');
        self::assertSame(['Planning'], $crawler->filter('#menu-principal a')->each(fn ($a) => trim($a->text())));
        // Pas de fiche à modifier : son nom mène à ses jetons d'API.
        self::assertSelectorExists('#lien-mon-compte[href="/jetons-api"]');
        self::assertSelectorTextContains('header', 'Pauline');
        $semaines = $crawler->filter('.g-semaines')->text();
        self::assertStringContainsString('Sonorisation', $semaines);
        self::assertStringNotContainsString('Diaporama', $semaines);
        self::assertCount(0, $crawler->filter('button:contains("Synchroniser")'));
        self::assertSelectorNotExists('#delier');
        self::assertSelectorNotExists('a[href^="/rappels/"]');

        // Le remplissage ne propose que la sonorisation.
        $crawler = $this->client->click($crawler->selectLink('Proposer un remplissage')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('main a[href="/personnes"]');
        $sono = $this->postes['sonorisation']->getId();
        $selects = $crawler->filter('select');
        self::assertGreaterThan(0, $selects->count());
        self::assertSame($selects->count(), $crawler->filter('select[name*="['.$sono.']"]')->count());

        // Même une saisie forgée pour un autre poste n'écrit que les siens.
        $formulaire = $crawler->selectButton('Écrire dans le Google Sheet')->form();
        $valeurs = $formulaire->getPhpValues();
        $date = array_key_first($valeurs['choix']);
        $felix = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'FÉLIX']);
        $valeurs['choix'][$date][$this->postes['diaporama']->getId()][0] = (string) $felix->getId();
        $this->client->request('POST', $formulaire->getUri(), $valeurs);
        $this->client->followRedirect();
        $this->em->clear();
        $postes = array_unique(array_map(fn (Affectation $a) => $a->getPoste()->getCle(), $this->em->getRepository(Affectation::class)->findAll()));
        self::assertSame(['sonorisation'], array_values($postes));
    }

    public function testUnResponsableDeDepartementNaPasLeResteDeLOutil(): void
    {
        $pauline = $this->responsableDuSon();
        $this->seConnecterComme($pauline);
        foreach (['/personnes', '/personnes/'.$pauline->getId(), '/personnes/nouvelle', '/postes', '/postes/nouveau', '/trimestres', '/parametres', '/parametres/messages', '/messages', '/trimestres/'.(new PeriodeTrimestre(2027, 1))->code().'/disponibilites', '/rappels/'.$this->trimestre->getId().'/2027-01-02'] as $adresse) {
            $this->client->request('GET', $adresse);
            self::assertResponseStatusCodeSame(403, $adresse);
        }
        foreach (['/postes/departements', '/trimestres/'.$this->trimestre->getId().'/synchroniser', '/personnes/identifier'] as $adresse) {
            $this->client->request('POST', $adresse);
            self::assertResponseStatusCodeSame(403, $adresse);
        }
    }

    public function testChacunVoitLesAlertesDeSesPostes(): void
    {
        $pauline = $this->responsableDuSon();
        $trimestre = $this->em->find(Trimestre::class, $this->trimestre->getId());
        $this->em->persist(new Alerte($trimestre, 'Alerte de la sonorisation', $this->em->find(Poste::class, $this->postes['sonorisation']->getId())));
        $this->em->persist($diapo = new Alerte($trimestre, 'Alerte du diaporama', $this->em->find(Poste::class, $this->postes['diaporama']->getId())));
        $this->em->persist($generale = new Alerte($trimestre, 'Alerte générale'));
        $this->em->flush();

        $this->seConnecterComme($pauline);
        $this->client->request('GET', '/planning');
        self::assertSelectorTextContains('section[aria-labelledby="a-traiter"]', 'Alerte de la sonorisation');
        self::assertSelectorTextNotContains('section[aria-labelledby="a-traiter"]', 'Alerte du diaporama');
        self::assertSelectorTextNotContains('section[aria-labelledby="a-traiter"]', 'Alerte générale');
        $jeton = $this->client->getCrawler()->filter('section[aria-labelledby="a-traiter"] input[name="_token"]')->attr('value');
        foreach ([$diapo, $generale] as $alerte) {
            $this->client->request('POST', '/alertes/'.$alerte->getId().'/traiter', ['_token' => $jeton]);
            self::assertResponseStatusCodeSame(403);
        }

        self::connecter($this->client);
        $this->client->request('GET', '/planning');
        foreach (['Alerte de la sonorisation', 'Alerte du diaporama', 'Alerte générale'] as $texte) {
            self::assertSelectorTextContains('section[aria-labelledby="a-traiter"]', $texte);
        }
    }

    public function testChangerDeDepartementFermeLaSession(): void
    {
        $pauline = $this->responsableDuSon();
        $this->seConnecterComme($pauline);
        $this->client->request('GET', '/planning');
        self::assertResponseIsSuccessful();

        // Devenue super admin : ses droits changent, elle se reconnecte.
        $this->em->find(Personne::class, $pauline->getId())->setDepartement(null);
        $this->em->flush();
        $this->client->request('GET', '/planning');
        self::assertResponseRedirects('/connexion');
    }
}
