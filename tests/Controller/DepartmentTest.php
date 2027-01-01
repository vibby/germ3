<?php

namespace App\Tests\Controller;

use App\Entity\Alert;
use App\Entity\Assignment;
use App\Entity\Department;
use App\Entity\Duty;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Security\AdminUser;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** Department coordinators: they only fill the duties of their department. */
final class DepartmentTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Quarter $quarter;
    /** @var array<string, Duty> */
    private array $duties = [];

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        self::mockTime('2026-12-24 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        foreach ($this->em->getRepository(Duty::class)->findAll() as $duty) {
            $this->duties[$duty->getKey()] = $duty;
        }
        foreach (['IRIS' => 'sonorisation', 'JULES' => 'sonorisation', 'KARL' => 'sonorisation', 'FÉLIX' => 'diaporama', 'HUGO' => 'diaporama', 'OLGA' => 'diaporama'] as $name => $key) {
            $person = new Person($name);
            $person->identify(mb_convert_case($person->getName(), \MB_CASE_TITLE), 'Test');
            $person->setRoles([$this->duties[$key]->getRole()]);
            $this->em->persist($person);
        }
        $this->em->flush();
        $this->quarter = $c->get(QuarterGenerator::class)->generateBlank(new QuarterPeriod(2027, 1));
    }

    /** Pauline, coordinator of the Sound department, attached to the sound duty. */
    private function soundCoordinator(): Person
    {
        $sound = new Department('Son');
        $this->em->persist($sound);
        Given::found($this->em->find(Duty::class, $this->duties['sonorisation']->getId()))->setDepartment($sound);
        $pauline = new Person('PAULINE');
        $pauline->identify(mb_convert_case($pauline->getName(), \MB_CASE_TITLE), 'Test');
        $pauline->setAdmin(true);
        $pauline->setEmail('pauline@example.org');
        $pauline->setPassword('empreinte-de-test');
        $pauline->setDepartment($sound);
        $this->em->persist($pauline);
        $this->em->flush();

        return $pauline;
    }

    private function logInAs(Person $person): void
    {
        $this->client->loginUser(AdminUser::of($person), 'main');
    }

    public function testASuperAdminManagesDepartments(): void
    {
        self::connect($this->client);
        $crawler = $this->client->request('GET', '/fr/postes');
        self::assertSelectorTextContains('section[aria-labelledby="departments"]', 'Un responsable rattaché à un département');
        $this->client->submit($crawler->selectButton('Ajouter un département')->form(['name' => '  Son   et vidéo ']));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', '« Son et vidéo » est créé');
        // A duplicate, even without accents or capitals, is refused.
        $this->client->submit($crawler->selectButton('Ajouter un département')->form(['name' => 'SON ET VIDEO']));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.is-error', 'existe déjà');
        self::assertSame(1, $this->em->getRepository(Department::class)->count([]));
        $this->client->submit($crawler->selectButton('Renommer')->form(['name' => 'Son']));
        $this->client->followRedirect();
        $sound = Given::found($this->em->getRepository(Department::class)->findOneBy([]));
        self::assertSame('Son', $sound->getName());

        // The sound duty joins the department.
        $soundDuty = $this->duties['sonorisation'];
        $crawler = $this->client->request('GET', '/fr/postes/'.$soundDuty->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['department' => (string) $sound->getId()]));
        $crawler = $this->client->followRedirect();
        self::assertSame($sound->getId(), Given::found($this->em->find(Duty::class, $soundDuty->getId()))->getDepartment()?->getId());
        self::assertSelectorTextContains('[data-department="'.$sound->getId().'"]', 'Sonorisation');

        // Iris, already an admin, becomes its coordinator, from her record.
        $iris = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        $iris->setAdmin(true);
        $iris->setEmail('iris@example.org');
        $iris->setPassword('empreinte-de-test');
        $this->em->flush();
        $crawler = $this->client->request('GET', '/fr/personnes/'.$iris->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['department' => (string) $sound->getId()]));
        $this->client->followRedirect();
        $this->em->clear();
        $iris = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        self::assertSame('Son', $iris->getDepartment()?->getName());
        self::assertFalse($iris->isSuperAdmin());

        // Deleting the department would make Iris a super admin: refused.
        $crawler = $this->client->request('GET', '/fr/postes');
        self::assertSelectorTextContains('[data-department="'.$sound->getId().'"]', 'Iris');
        $this->client->submit($crawler->filter('[data-department="'.$sound->getId().'"]')->selectButton('Supprimer')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-error', 'a encore 1 responsable(s)');
        self::assertSame(1, $this->em->getRepository(Department::class)->count([]));

        // Without a coordinator, it can be deleted; its duties no longer have a department.
        $crawler = $this->client->request('GET', '/fr/personnes/'.$iris->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['department' => '0']));
        $this->em->clear();
        self::assertTrue(Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']))->isSuperAdmin());
        $crawler = $this->client->request('GET', '/fr/postes');
        $this->client->submit($crawler->filter('[data-department="'.$sound->getId().'"]')->selectButton('Supprimer')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'est supprimé');
        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(Department::class)->count([]));
        self::assertNull(Given::found($this->em->find(Duty::class, $soundDuty->getId()))->getDepartment());
    }

    public function testADepartmentCoordinatorOnlyFillsTheirDuties(): void
    {
        $this->logInAs($this->soundCoordinator());
        $crawler = $this->client->request('GET', '/fr/planning');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Département Son');
        self::assertSame(['Planning'], $crawler->filter('#main-menu a')->each(fn ($a) => trim($a->text())));
        // No record to edit: her name leads to her API tokens.
        self::assertSelectorExists('#my-account-link[href="/fr/jetons-api"]');
        self::assertSelectorTextContains('header', 'Pauline');
        $weeks = $crawler->filter('.g-weeks')->text();
        self::assertStringContainsString('Sonorisation', $weeks);
        self::assertStringNotContainsString('Diaporama', $weeks);
        self::assertCount(0, $crawler->filter('button:contains("Synchroniser")'));
        self::assertSelectorNotExists('#unlink');
        self::assertSelectorNotExists('a[href^="/fr/rappels/"]');

        // Filling only offers sound.
        $crawler = $this->client->click($crawler->selectLink('Proposer un remplissage')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('main a[href="/fr/personnes"]');
        $soundDuty = $this->duties['sonorisation']->getId();
        $selects = $crawler->filter('select');
        self::assertGreaterThan(0, $selects->count());
        self::assertCount($selects->count(), $crawler->filter('select[name*="['.$soundDuty.']"]'));

        // Even a forged input for another duty writes only hers.
        $form = $crawler->selectButton('Écrire dans le Google Sheet')->form();
        $values = $form->getPhpValues();
        $choice = Given::array($values['choice']);
        $date = array_key_first($choice);
        $felix = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'FÉLIX']));
        $choice[$date] = [Given::found($this->duties['diaporama']->getId()) => [(string) $felix->getId()]] + Given::array($choice[$date]);
        $this->client->request('POST', $form->getUri(), ['choice' => $choice] + $values);
        $this->client->followRedirect();
        $this->em->clear();
        $duties = array_unique(array_map(fn (Assignment $a) => $a->getDuty()->getKey(), $this->em->getRepository(Assignment::class)->findAll()));
        self::assertSame(['sonorisation'], array_values($duties));
    }

    public function testADepartmentCoordinatorSeesOnlyTheirPeopleInTheViews(): void
    {
        $this->logInAs($this->soundCoordinator());
        foreach (['/fr/planning/repartition' => '#balance tbody th', '/fr/planning/reponses' => '#responses tbody th'] as $address => $names) {
            $crawler = $this->client->request('GET', $address);
            self::assertResponseIsSuccessful();
            $people = implode(' ', $crawler->filter($names)->each(fn ($n) => $n->text()));
            self::assertStringContainsString('Iris', $people, $address);
            self::assertStringNotContainsString('Félix', $people, $address);
        }
        $crawler = $this->client->request('GET', '/fr/planning/imprimer');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Diaporama', $crawler->filter('.g-print-table thead')->text());
        // Sharing the whole schedule is for the super admins.
        self::assertSelectorNotExists('#share');
        $this->client->request('POST', '/fr/planning/imprimer', ['action' => 'create']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testADepartmentCoordinatorDoesNotHaveTheRestOfTheTool(): void
    {
        $pauline = $this->soundCoordinator();
        $this->logInAs($pauline);
        foreach (['/fr/personnes', '/fr/personnes/'.$pauline->getId(), '/fr/personnes/nouvelle', '/fr/postes', '/fr/postes/nouveau', '/fr/trimestres', '/fr/parametres', '/fr/parametres/messages', '/fr/messages', '/fr/trimestres/'.(new QuarterPeriod(2027, 1))->code().'/disponibilites', '/fr/rappels/'.$this->quarter->getId().'/2027-01-02'] as $address) {
            $this->client->request('GET', $address);
            self::assertResponseStatusCodeSame(403, $address);
        }
        foreach (['/fr/postes/departements', '/fr/trimestres/'.$this->quarter->getId().'/synchroniser', '/fr/personnes/identifier'] as $address) {
            $this->client->request('POST', $address);
            self::assertResponseStatusCodeSame(403, $address);
        }
    }

    public function testEveryoneSeesTheAlertsOfTheirDuties(): void
    {
        $pauline = $this->soundCoordinator();
        $quarter = $this->em->find(Quarter::class, $this->quarter->getId());
        $this->em->persist(new Alert($quarter, 'Alerte de la sonorisation', $this->em->find(Duty::class, $this->duties['sonorisation']->getId())));
        $this->em->persist($slides = new Alert($quarter, 'Alerte du diaporama', $this->em->find(Duty::class, $this->duties['diaporama']->getId())));
        $this->em->persist($general = new Alert($quarter, 'Alerte générale'));
        $this->em->flush();

        $this->logInAs($pauline);
        $this->client->request('GET', '/fr/planning');
        self::assertSelectorTextContains('section[aria-labelledby="to-handle"]', 'Alerte de la sonorisation');
        self::assertSelectorTextNotContains('section[aria-labelledby="to-handle"]', 'Alerte du diaporama');
        self::assertSelectorTextNotContains('section[aria-labelledby="to-handle"]', 'Alerte générale');
        $token = $this->client->getCrawler()->filter('section[aria-labelledby="to-handle"] input[name="_token"]')->attr('value');
        foreach ([$slides, $general] as $alert) {
            $this->client->request('POST', '/fr/alertes/'.$alert->getId().'/traiter', ['_token' => $token]);
            self::assertResponseStatusCodeSame(403);
        }

        self::connect($this->client);
        $this->client->request('GET', '/fr/planning');
        foreach (['Alerte de la sonorisation', 'Alerte du diaporama', 'Alerte générale'] as $text) {
            self::assertSelectorTextContains('section[aria-labelledby="to-handle"]', $text);
        }
    }

    public function testChangingDepartmentClosesTheSession(): void
    {
        $pauline = $this->soundCoordinator();
        $this->logInAs($pauline);
        $this->client->request('GET', '/fr/planning');
        self::assertResponseIsSuccessful();

        // Now a super admin: her rights change, she logs in again.
        Given::found($this->em->find(Person::class, $pauline->getId()))->setDepartment(null);
        $this->em->flush();
        $this->client->request('GET', '/fr/planning');
        self::assertResponseRedirects('/fr/connexion');
    }
}
