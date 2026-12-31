<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\Department;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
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
    private \App\Entity\Quarter $trimestre;
    /** @var array<string, \App\Entity\Duty> */
    private array $postes = [];

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        self::mockTime('2026-12-24 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        foreach ($this->em->getRepository(\App\Entity\Duty::class)->findAll() as $poste) {
            $this->postes[$poste->getKey()] = $poste;
        }
        foreach (['IRIS' => 'sonorisation', 'JULES' => 'sonorisation', 'KARL' => 'sonorisation', 'FÉLIX' => 'diaporama', 'HUGO' => 'diaporama', 'OLGA' => 'diaporama'] as $nom => $cle) {
            $personne = new \App\Entity\Person($nom);
        $personne->identify(mb_convert_case($personne->getName(), \MB_CASE_TITLE), 'Test');
            $personne->setRoles([$this->postes[$cle]->getRole()]);
            $this->em->persist($personne);
        }
        $this->em->flush();
        $this->trimestre = $c->get(GenerateurTrimestre::class)->genererVierge(new PeriodeTrimestre(2027, 1));
    }

    /** Pauline, responsable du département Son, rattaché au poste sonorisation. */
    private function responsableDuSon(): \App\Entity\Person
    {
        $son = new \App\Entity\Department('Son');
        $this->em->persist($son);
        $this->em->find(\App\Entity\Duty::class, $this->postes['sonorisation']->getId())->setDepartment($son);
        $pauline = new \App\Entity\Person('PAULINE');
        $pauline->identify(mb_convert_case($pauline->getName(), \MB_CASE_TITLE), 'Test');
        $pauline->setAdmin(true);
        $pauline->setEmail('pauline@example.org');
        $pauline->setPassword('empreinte-de-test');
        $pauline->setDepartment($son);
        $this->em->persist($pauline);
        $this->em->flush();

        return $pauline;
    }

    private function seConnecterComme(\App\Entity\Person $personne): void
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
        self::assertSame(1, $this->em->getRepository(\App\Entity\Department::class)->count([]));
        $this->client->submit($crawler->selectButton('Renommer')->form(['nom' => 'Son']));
        $this->client->followRedirect();
        $son = $this->em->getRepository(\App\Entity\Department::class)->findOneBy([]);
        self::assertSame('Son', $son->getName());

        // Le poste sonorisation rejoint le département.
        $sono = $this->postes['sonorisation'];
        $crawler = $this->client->request('GET', '/postes/'.$sono->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['departement' => (string) $son->getId()]));
        $crawler = $this->client->followRedirect();
        self::assertSame($son->getId(), $this->em->find(\App\Entity\Duty::class, $sono->getId())->getDepartment()?->getId());
        self::assertSelectorTextContains('[data-departement="'.$son->getId().'"]', 'Sonorisation');

        // Iris, déjà admin, en devient responsable, depuis sa fiche.
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        $iris->setAdmin(true);
        $iris->setEmail('iris@example.org');
        $iris->setPassword('empreinte-de-test');
        $this->em->flush();
        $crawler = $this->client->request('GET', '/personnes/'.$iris->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['departement' => (string) $son->getId()]));
        $this->client->followRedirect();
        $this->em->clear();
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        self::assertSame('Son', $iris->getDepartment()?->getName());
        self::assertFalse($iris->isSuperAdmin());

        // Supprimer le département ferait d'Iris une super admin : refusé.
        $crawler = $this->client->request('GET', '/postes');
        self::assertSelectorTextContains('[data-departement="'.$son->getId().'"]', 'Iris');
        $this->client->submit($crawler->filter('[data-departement="'.$son->getId().'"]')->selectButton('Supprimer')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-erreur', 'a encore 1 responsable(s)');
        self::assertSame(1, $this->em->getRepository(\App\Entity\Department::class)->count([]));

        // Sans responsable, il se supprime ; ses postes n'ont plus de département.
        $crawler = $this->client->request('GET', '/personnes/'.$iris->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['departement' => '0']));
        $this->em->clear();
        self::assertTrue($this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS'])->isSuperAdmin());
        $crawler = $this->client->request('GET', '/postes');
        $this->client->submit($crawler->filter('[data-departement="'.$son->getId().'"]')->selectButton('Supprimer')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-succes', 'est supprimé');
        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(\App\Entity\Department::class)->count([]));
        self::assertNull($this->em->find(\App\Entity\Duty::class, $sono->getId())->getDepartment());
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
        $felix = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'FÉLIX']);
        $valeurs['choix'][$date][$this->postes['diaporama']->getId()][0] = (string) $felix->getId();
        $this->client->request('POST', $formulaire->getUri(), $valeurs);
        $this->client->followRedirect();
        $this->em->clear();
        $postes = array_unique(array_map(fn (\App\Entity\Assignment $a) => $a->getDuty()->getKey(), $this->em->getRepository(\App\Entity\Assignment::class)->findAll()));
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
        $trimestre = $this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId());
        $this->em->persist(new \App\Entity\Alert($trimestre, 'Alerte de la sonorisation', $this->em->find(\App\Entity\Duty::class, $this->postes['sonorisation']->getId())));
        $this->em->persist($diapo = new \App\Entity\Alert($trimestre, 'Alerte du diaporama', $this->em->find(\App\Entity\Duty::class, $this->postes['diaporama']->getId())));
        $this->em->persist($generale = new \App\Entity\Alert($trimestre, 'Alerte générale'));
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
        $this->em->find(\App\Entity\Person::class, $pauline->getId())->setDepartment(null);
        $this->em->flush();
        $this->client->request('GET', '/planning');
        self::assertResponseRedirects('/connexion');
    }
}
