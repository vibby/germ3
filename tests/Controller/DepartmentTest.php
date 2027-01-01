<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\Department;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Security\AdminUser;
use App\Tests\Support\EmptyDatabase;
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
    private \App\Entity\Quarter $quarter;
    /** @var array<string, \App\Entity\Duty> */
    private array $duties = [];

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        self::mockTime('2026-12-24 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        foreach ($this->em->getRepository(\App\Entity\Duty::class)->findAll() as $duty) {
            $this->duties[$duty->getKey()] = $duty;
        }
        foreach (['IRIS' => 'sonorisation', 'JULES' => 'sonorisation', 'KARL' => 'sonorisation', 'FÉLIX' => 'diaporama', 'HUGO' => 'diaporama', 'OLGA' => 'diaporama'] as $name => $key) {
            $person = new \App\Entity\Person($name);
        $person->identify(mb_convert_case($person->getName(), \MB_CASE_TITLE), 'Test');
            $person->setRoles([$this->duties[$key]->getRole()]);
            $this->em->persist($person);
        }
        $this->em->flush();
        $this->quarter = $c->get(QuarterGenerator::class)->generateBlank(new QuarterPeriod(2027, 1));
    }

    /** Pauline, coordinator of the Sound department, attached to the sound duty. */
    private function soundCoordinator(): \App\Entity\Person
    {
        $sound = new \App\Entity\Department('Son');
        $this->em->persist($sound);
        $this->em->find(\App\Entity\Duty::class, $this->duties['sonorisation']->getId())->setDepartment($sound);
        $pauline = new \App\Entity\Person('PAULINE');
        $pauline->identify(mb_convert_case($pauline->getName(), \MB_CASE_TITLE), 'Test');
        $pauline->setAdmin(true);
        $pauline->setEmail('pauline@example.org');
        $pauline->setPassword('empreinte-de-test');
        $pauline->setDepartment($sound);
        $this->em->persist($pauline);
        $this->em->flush();

        return $pauline;
    }

    private function logInAs(\App\Entity\Person $person): void
    {
        $this->client->loginUser(AdminUser::of($person), 'main');
    }

    public function testASuperAdminManagesDepartments(): void
    {
        self::connect($this->client);
        $crawler = $this->client->request('GET', '/postes');
        self::assertSelectorTextContains('section[aria-labelledby="departments"]', 'Un responsable rattaché à un département');
        $this->client->submit($crawler->selectButton('Ajouter un département')->form(['name' => '  Son   et vidéo ']));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', '« Son et vidéo » est créé');
        // A duplicate, even without accents or capitals, is refused.
        $this->client->submit($crawler->selectButton('Ajouter un département')->form(['name' => 'SON ET VIDEO']));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.is-error', 'existe déjà');
        self::assertSame(1, $this->em->getRepository(\App\Entity\Department::class)->count([]));
        $this->client->submit($crawler->selectButton('Renommer')->form(['name' => 'Son']));
        $this->client->followRedirect();
        $sound = $this->em->getRepository(\App\Entity\Department::class)->findOneBy([]);
        self::assertSame('Son', $sound->getName());

        // The sound duty joins the department.
        $soundDuty = $this->duties['sonorisation'];
        $crawler = $this->client->request('GET', '/postes/'.$soundDuty->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['department' => (string) $sound->getId()]));
        $crawler = $this->client->followRedirect();
        self::assertSame($sound->getId(), $this->em->find(\App\Entity\Duty::class, $soundDuty->getId())->getDepartment()?->getId());
        self::assertSelectorTextContains('[data-department="'.$sound->getId().'"]', 'Sonorisation');

        // Iris, already an admin, becomes its coordinator, from her record.
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        $iris->setAdmin(true);
        $iris->setEmail('iris@example.org');
        $iris->setPassword('empreinte-de-test');
        $this->em->flush();
        $crawler = $this->client->request('GET', '/personnes/'.$iris->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['department' => (string) $sound->getId()]));
        $this->client->followRedirect();
        $this->em->clear();
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        self::assertSame('Son', $iris->getDepartment()?->getName());
        self::assertFalse($iris->isSuperAdmin());

        // Deleting the department would make Iris a super admin: refused.
        $crawler = $this->client->request('GET', '/postes');
        self::assertSelectorTextContains('[data-department="'.$sound->getId().'"]', 'Iris');
        $this->client->submit($crawler->filter('[data-department="'.$sound->getId().'"]')->selectButton('Supprimer')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-error', 'a encore 1 responsable(s)');
        self::assertSame(1, $this->em->getRepository(\App\Entity\Department::class)->count([]));

        // Without a coordinator, it can be deleted; its duties no longer have a department.
        $crawler = $this->client->request('GET', '/personnes/'.$iris->getId());
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['department' => '0']));
        $this->em->clear();
        self::assertTrue($this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS'])->isSuperAdmin());
        $crawler = $this->client->request('GET', '/postes');
        $this->client->submit($crawler->filter('[data-department="'.$sound->getId().'"]')->selectButton('Supprimer')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'est supprimé');
        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(\App\Entity\Department::class)->count([]));
        self::assertNull($this->em->find(\App\Entity\Duty::class, $soundDuty->getId())->getDepartment());
    }

    public function testADepartmentCoordinatorOnlyFillsTheirDuties(): void
    {
        $this->logInAs($this->soundCoordinator());
        $crawler = $this->client->request('GET', '/planning');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Département Son');
        self::assertSame(['Planning'], $crawler->filter('#main-menu a')->each(fn ($a) => trim($a->text())));
        // No record to edit: her name leads to her API tokens.
        self::assertSelectorExists('#my-account-link[href="/jetons-api"]');
        self::assertSelectorTextContains('header', 'Pauline');
        $weeks = $crawler->filter('.g-weeks')->text();
        self::assertStringContainsString('Sonorisation', $weeks);
        self::assertStringNotContainsString('Diaporama', $weeks);
        self::assertCount(0, $crawler->filter('button:contains("Synchroniser")'));
        self::assertSelectorNotExists('#unlink');
        self::assertSelectorNotExists('a[href^="/rappels/"]');

        // Filling only offers sound.
        $crawler = $this->client->click($crawler->selectLink('Proposer un remplissage')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('main a[href="/personnes"]');
        $soundDuty = $this->duties['sonorisation']->getId();
        $selects = $crawler->filter('select');
        self::assertGreaterThan(0, $selects->count());
        self::assertSame($selects->count(), $crawler->filter('select[name*="['.$soundDuty.']"]')->count());

        // Even a forged input for another duty writes only hers.
        $form = $crawler->selectButton('Écrire dans le Google Sheet')->form();
        $values = $form->getPhpValues();
        $date = array_key_first($values['choice']);
        $felix = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'FÉLIX']);
        $values['choice'][$date][$this->duties['diaporama']->getId()][0] = (string) $felix->getId();
        $this->client->request('POST', $form->getUri(), $values);
        $this->client->followRedirect();
        $this->em->clear();
        $duties = array_unique(array_map(fn (\App\Entity\Assignment $a) => $a->getDuty()->getKey(), $this->em->getRepository(\App\Entity\Assignment::class)->findAll()));
        self::assertSame(['sonorisation'], array_values($duties));
    }

    public function testADepartmentCoordinatorSeesOnlyTheirPeopleInTheViews(): void
    {
        $this->logInAs($this->soundCoordinator());
        foreach (['/planning/repartition' => '#balance tbody th', '/planning/reponses' => '#responses tbody th'] as $address => $names) {
            $crawler = $this->client->request('GET', $address);
            self::assertResponseIsSuccessful();
            $people = implode(' ', $crawler->filter($names)->each(fn ($n) => $n->text()));
            self::assertStringContainsString('Iris', $people, $address);
            self::assertStringNotContainsString('Félix', $people, $address);
        }
        $crawler = $this->client->request('GET', '/planning/imprimer');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Diaporama', $crawler->filter('.g-print-table thead')->text());
        // Sharing the whole schedule is for the super admins.
        self::assertSelectorNotExists('#share');
        $this->client->request('POST', '/planning/imprimer', ['action' => 'create']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testADepartmentCoordinatorDoesNotHaveTheRestOfTheTool(): void
    {
        $pauline = $this->soundCoordinator();
        $this->logInAs($pauline);
        foreach (['/personnes', '/personnes/'.$pauline->getId(), '/personnes/nouvelle', '/postes', '/postes/nouveau', '/trimestres', '/parametres', '/parametres/messages', '/messages', '/trimestres/'.(new QuarterPeriod(2027, 1))->code().'/disponibilites', '/rappels/'.$this->quarter->getId().'/2027-01-02'] as $address) {
            $this->client->request('GET', $address);
            self::assertResponseStatusCodeSame(403, $address);
        }
        foreach (['/postes/departements', '/trimestres/'.$this->quarter->getId().'/synchroniser', '/personnes/identifier'] as $address) {
            $this->client->request('POST', $address);
            self::assertResponseStatusCodeSame(403, $address);
        }
    }

    public function testEveryoneSeesTheAlertsOfTheirDuties(): void
    {
        $pauline = $this->soundCoordinator();
        $quarter = $this->em->find(\App\Entity\Quarter::class, $this->quarter->getId());
        $this->em->persist(new \App\Entity\Alert($quarter, 'Alerte de la sonorisation', $this->em->find(\App\Entity\Duty::class, $this->duties['sonorisation']->getId())));
        $this->em->persist($slides = new \App\Entity\Alert($quarter, 'Alerte du diaporama', $this->em->find(\App\Entity\Duty::class, $this->duties['diaporama']->getId())));
        $this->em->persist($general = new \App\Entity\Alert($quarter, 'Alerte générale'));
        $this->em->flush();

        $this->logInAs($pauline);
        $this->client->request('GET', '/planning');
        self::assertSelectorTextContains('section[aria-labelledby="to-handle"]', 'Alerte de la sonorisation');
        self::assertSelectorTextNotContains('section[aria-labelledby="to-handle"]', 'Alerte du diaporama');
        self::assertSelectorTextNotContains('section[aria-labelledby="to-handle"]', 'Alerte générale');
        $token = $this->client->getCrawler()->filter('section[aria-labelledby="to-handle"] input[name="_token"]')->attr('value');
        foreach ([$slides, $general] as $alert) {
            $this->client->request('POST', '/alertes/'.$alert->getId().'/traiter', ['_token' => $token]);
            self::assertResponseStatusCodeSame(403);
        }

        self::connect($this->client);
        $this->client->request('GET', '/planning');
        foreach (['Alerte de la sonorisation', 'Alerte du diaporama', 'Alerte générale'] as $text) {
            self::assertSelectorTextContains('section[aria-labelledby="to-handle"]', $text);
        }
    }

    public function testChangingDepartmentClosesTheSession(): void
    {
        $pauline = $this->soundCoordinator();
        $this->logInAs($pauline);
        $this->client->request('GET', '/planning');
        self::assertResponseIsSuccessful();

        // Now a super admin: her rights change, she logs in again.
        $this->em->find(\App\Entity\Person::class, $pauline->getId())->setDepartment(null);
        $this->em->flush();
        $this->client->request('GET', '/planning');
        self::assertResponseRedirects('/connexion');
    }
}
