<?php

namespace App\Tests\Controller;

use App\Entity\Person;
use App\Planning\Quarter\QuarterGenerator;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeSheets;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class ScheduleControllerTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;
    use ClockSensitiveTrait;

    private const ADRESSE = 'https://docs.google.com/spreadsheets/d/sheet-de-test-0000000000/edit#gid=0';

    private function connected(): KernelBrowser
    {
        $client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        // Keeps the same container, hence the same fake Sheet, from one request to the next.
        $client->disableReboot();
        $this->emptyDatabase(static::getContainer()->get(EntityManagerInterface::class));
        $this->knowVolunteers(static::getContainer()->get(EntityManagerInterface::class));
        static::getContainer()->get(FakeSheets::class)->files['sheet-de-test-0000000000'] = FakeSheets::schedule();

        return $client;
    }

    public function testHomeRequiresLogin(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $client->request('GET', '/fr/planning');

        self::assertResponseRedirects('/fr/connexion');
    }

    public function testWithoutAQuarterLinkingASheetIsOffered(): void
    {
        $client = $this->connected();
        $client->request('GET', '/fr/planning');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Planning');
        self::assertSelectorTextContains('main', 'Relier un Google Sheet');
    }

    public function testLinkingASheetImportsAndShowsTheSchedule(): void
    {
        $client = $this->connected();
        $crawler = $client->request('GET', '/fr/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form([
            'label' => 'Janvier – mars 2027',
            'address' => self::ADRESSE,
        ]));
        self::assertResponseRedirects();
        $crawler = $client->followRedirect();

        self::assertSelectorTextContains('h1', 'Janvier – mars 2027');
        self::assertSelectorTextContains('.g-flash', 'Planning importé');
        self::assertCount(3, $crawler->filter('.g-week'));
        $firstOne = $crawler->filter('.g-week')->first()->text();
        self::assertStringContainsString('Semaine du 2 janvier 2027', $firstOne);
        // Summary view: only the next week is expanded, without a table to scroll.
        self::assertCount(1, $crawler->filter('.g-week[open]'));
        self::assertStringContainsString('Semaine du 2 janvier 2027', $crawler->filter('.g-week[open] summary')->text());
        self::assertCount(0, $crawler->filter('.g-scroll table'));
        self::assertStringContainsString('Iris', $firstOne);
        self::assertStringContainsString('Gaspard', $firstOne);
        // On 9 January, a single person on projection: an unfilled slot.
        self::assertStringContainsString('Non pourvu', $crawler->filter('.g-week')->eq(1)->text());
        self::assertSelectorTextNotContains('.g-weeks dt', 'Programme');
    }

    public function testSyncPicksUpTheSheetChanges(): void
    {
        $client = $this->connected();
        $crawler = $client->request('GET', '/fr/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['label' => 'T1', 'address' => self::ADRESSE]));
        $crawler = $client->followRedirect();

        static::getContainer()->get(FakeSheets::class)->type('sheet-de-test-0000000000', 'D8', "HUGO\nZOÉ");
        $client->submit($crawler->selectButton('Synchroniser')->form());
        $crawler = $client->followRedirect();

        self::assertSelectorTextContains('.g-flash', '1 changement(s) repris du Google Sheet. 1 point(s) à vérifier.');
        self::assertStringContainsString('« ZOÉ » ne correspond à personne', $crawler->filter('section')->text());

        $client->submit($crawler->selectButton('Créer Zoé')->form());
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'ZOÉ est maintenant dans la liste');
        self::assertStringContainsString('Zoé', $crawler->filter('.g-week')->eq(1)->text());
        self::assertCount(0, $crawler->filter('#to-handle'));
    }

    public function testCreatingWithoutTheRoleKeepsTheSlotWithoutFlaggingIt(): void
    {
        $client = $this->connected();
        $crawler = $client->request('GET', '/fr/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['label' => 'T1', 'address' => self::ADRESSE]));
        $crawler = $client->followRedirect();
        static::getContainer()->get(FakeSheets::class)->type('sheet-de-test-0000000000', 'D8', "HUGO\nZOÉ");
        $client->submit($crawler->selectButton('Synchroniser')->form());
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Lui donner le rôle Vidéo, qu’elle soit créée ou associée', $crawler->filter('[data-unknown]')->text());

        $form = $crawler->selectButton('Créer Zoé')->form();
        Given::choice($form, 'with_duties')->untick();
        $client->submit($form);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'ZOÉ est maintenant dans la liste');
        self::assertCount(0, $crawler->filter('#to-handle'));
        $zoe = Given::found(static::getContainer()->get(EntityManagerInterface::class)->getRepository(Person::class)->findOneBy(['name' => 'ZOÉ']));
        self::assertCount(0, $zoe->getRoles());
    }

    public function testLinkAnUnknownNameToAnExistingPerson(): void
    {
        $client = $this->connected();
        $crawler = $client->request('GET', '/fr/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['label' => 'T1', 'address' => self::ADRESSE]));
        $crawler = $client->followRedirect();
        $sheets = static::getContainer()->get(FakeSheets::class);
        // A typo: Karl, who only did sound.
        $sheets->type('sheet-de-test-0000000000', 'D8', "HUGO\nKARLL");
        $client->submit($crawler->selectButton('Synchroniser')->form());
        $crawler = $client->followRedirect();

        // The person with the closest name is already chosen.
        self::assertSame('Karl', $crawler->filter('select[name=person] option[selected]')->text());
        $form = $crawler->selectButton('Associer')->form();
        $client->submit($form);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.g-flash', '« KARLL » est maintenant reconnu comme KARL');
        self::assertCount(0, $crawler->filter('#to-handle'));

        $karl = Given::found(static::getContainer()->get(EntityManagerInterface::class)->getRepository(Person::class)->findOneBy(['name' => 'KARL']));
        self::assertSame(['KARLL'], $karl->getAlias());
        self::assertCount(2, $karl->getRoles());

        // The same form sent again does nothing.
        $client->submit($form);
        $client->followRedirect();
        self::assertSelectorTextContains('.is-error', 'n’est plus un nom inconnu');

        // The next synchronisation recognises him elsewhere.
        $sheets->type('sheet-de-test-0000000000', 'C9', "IRIS\nKARLL");
        $client->submit($client->request('GET', '/fr/planning')->selectButton('Synchroniser')->form());
        self::assertCount(0, $client->followRedirect()->filter('#to-handle'));
    }

    public function testTwoSheetsOnTheSameDatesAreRefused(): void
    {
        $client = $this->connected();
        $crawler = $client->request('GET', '/fr/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['label' => 'T1', 'address' => self::ADRESSE]));
        static::getContainer()->get(FakeSheets::class)->files['copie-du-sheet-00000000'] = FakeSheets::schedule();

        $crawler = $client->request('GET', '/fr/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['label' => 'Copie', 'address' => 'https://docs.google.com/spreadsheets/d/copie-du-sheet-00000000/edit']));
        $client->followRedirect();
        self::assertSelectorTextContains('.is-error', 'Ce Google Sheet n’est pas relié : ses dates (dont le samedi 2 janv.) sont déjà celles du trimestre « T1 »');
        self::assertSame(1, static::getContainer()->get(EntityManagerInterface::class)->getRepository(\App\Entity\Quarter::class)->count([]));
    }

    public function testKeepAsTextWhatIsNotAPerson(): void
    {
        $client = $this->connected();
        $crawler = $client->request('GET', '/fr/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['label' => 'T1', 'address' => self::ADRESSE]));
        $crawler = $client->followRedirect();
        $sheets = static::getContainer()->get(FakeSheets::class);
        $sheets->type('sheet-de-test-0000000000', 'D8', "HUGO\nREUNION");
        $client->submit($crawler->selectButton('Synchroniser')->form());
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('section[aria-labelledby=to-handle]', '« REUNION »');

        $client->submit($crawler->selectButton('Garder comme texte')->form());
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.g-flash', '« REUNION » est gardé comme texte');
        self::assertCount(0, $crawler->filter('#to-handle'));
        self::assertNull(static::getContainer()->get(EntityManagerInterface::class)->getRepository(Person::class)->findOneBy(['name' => 'REUNION']));
        self::assertSame(['REUNION'], $crawler->filter('.g-chip.is-note > span:first-child')->each(fn ($c) => $c->text()));

        // It stays a text on the next imports, even when its cell changes.
        $sheets->type('sheet-de-test-0000000000', 'D8', "HUGO\nRéunion");
        $client->submit($crawler->selectButton('Synchroniser')->form());
        $crawler = $client->followRedirect();
        self::assertCount(0, $crawler->filter('#to-handle'));
        self::assertSame(['Réunion'], $crawler->filter('.g-chip.is-note > span:first-child')->each(fn ($c) => $c->text()));

        // It is listed in the settings, where it can be removed.
        $crawler = $client->request('GET', '/fr/parametres');
        self::assertSelectorTextContains('[aria-labelledby=texts] textarea', 'REUNION');
        $client->submit($crawler->selectButton('Enregistrer les textes')->form(['texts' => "Baptême\n\n"]));
        $client->followRedirect();
        self::assertSelectorTextContains('textarea[name=texts]', 'Baptême');
    }

    public function testAPersonWithoutTheDuty(): void
    {
        $client = $this->connected();
        $crawler = $client->request('GET', '/fr/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['label' => 'T1', 'address' => self::ADRESSE]));
        $crawler = $client->followRedirect();
        $sheets = static::getContainer()->get(FakeSheets::class);
        $gaspard = fn () => static::getContainer()->get(EntityManagerInterface::class)->getRepository(Person::class)->findOneBy(['name' => 'GASPARD']);
        $sync = function () use ($client) {
            $client->submit($client->request('GET', '/fr/planning')->selectButton('Synchroniser')->form());

            return $client->followRedirect();
        };

        // Gaspard does slides and video, not sound: he is kept without the duty.
        $sheets->type('sheet-de-test-0000000000', 'D9', "JULES\nGASPARD");
        $crawler = $sync();
        self::assertStringContainsString('Gaspard n’a pas le rôle Sonorisation (samedi 9 janv.)', $crawler->filter('section')->text());
        $client->submit($crawler->selectButton('Garder sans le rôle')->form());
        $crawler = $client->followRedirect();
        self::assertCount(0, $crawler->filter('#to-handle'));
        self::assertStringContainsString('Gaspard', $crawler->filter('.g-week')->eq(1)->text());
        self::assertCount(2, Given::found($gaspard())->getRoles());
        self::assertCount(0, $sync()->filter('#to-handle'));

        // A new slot is pointed out; this time the duty is added to him.
        $sheets->type('sheet-de-test-0000000000', 'C9', "IRIS\nGASPARD");
        $client->submit($sync()->selectButton('Lui ajouter le rôle')->form());
        self::assertCount(0, $client->followRedirect()->filter('#to-handle'));
        self::assertCount(3, Given::found($gaspard())->getRoles());

        // Linking an unknown name without giving the duty.
        $sheets->type('sheet-de-test-0000000000', 'D8', "HUGO\nIRISS");
        $form = $sync()->selectButton('Associer')->form();
        Given::choice($form, 'with_duties')->untick();
        $client->submit($form);
        self::assertCount(0, $client->followRedirect()->filter('#to-handle'));
        $iris = Given::found(static::getContainer()->get(EntityManagerInterface::class)->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        self::assertCount(1, $iris->getRoles());
    }

    public function testPrepareTheNextQuarter(): void
    {
        $client = $this->connected();
        $crawler = $client->request('GET', '/fr/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['label' => 'T1', 'address' => self::ADRESSE]));
        // Too early: the April quarter starts in more than two months.
        self::mockTime('2027-01-31 12:00');
        $client->followRedirect();
        self::assertSelectorTextNotContains('main', 'n’existe pas encore');
        // Past weeks are not shown.
        self::assertSelectorNotExists('.g-week');
        self::assertSelectorTextContains('main', '3 semaines passées, non affichées.');
        self::mockTime('2027-01-10 12:00');
        $crawler = $client->request('GET', '/fr/planning');
        self::assertSame(['Semaine du 9 janvier 2027', 'Semaine du 16 janvier 2027'], $crawler->filter('.g-week__date')->each(fn ($d) => $d->text()));
        self::mockTime('2027-01-31 12:00');

        self::mockTime('2027-02-01 12:00');
        $crawler = $client->request('GET', '/fr/planning');
        $client->submit($crawler->selectButton('Préparer avril – juin 2027')->form());
        $crawler = $client->followRedirect();

        self::assertSelectorTextContains('h1', 'Avril – juin 2027');
        self::assertSelectorTextContains('.g-flash', 'est prêt');
        self::assertStringContainsString('Semaine du 3 avril 2027', $crawler->filter('.g-week')->first()->text());
        self::assertSelectorTextNotContains('main', 'Préparer juillet');
        // The link to an already created quarter stays shown.
        $client->request('GET', '/fr/planning?quarter=1');
        self::assertSelectorTextContains('main', 'Trimestre suivant : Avril – juin 2027');
    }

    public function testTakeOverThePreviousQuarterFromTheQuartersPage(): void
    {
        $client = $this->connected();
        $crawler = $client->request('GET', '/fr/trimestres');
        self::assertSelectorNotExists('button:contains("Reprendre")');
        $client->submit($crawler->selectButton('Relier et importer')->form(['label' => 'T1', 'address' => self::ADRESSE]));

        $generator = static::getContainer()->get(QuarterGenerator::class);
        $next = $generator->upcomingPeriod();
        $crawler = $client->request('GET', '/fr/trimestres');
        self::assertSelectorTextNotContains('main', '« Préparer »');
        if (null === $generator->quarterOf($next->previous())) {
            self::assertSelectorNotExists('button:contains("Reprendre")');

            return;
        }
        // The linked quarter comes before the next one: the new Sheet can take over its own.
        $client->submit($crawler->selectButton('Reprendre t1')->form());
        $client->followRedirect();
        self::assertSelectorTextContains('h1', $next->label());
        self::assertSelectorTextContains('.g-flash', 'est prêt');
    }

    public function testCreateABlankSheetThenFillIt(): void
    {
        $client = $this->connected();
        $next = static::getContainer()->get(QuarterGenerator::class)->upcomingPeriod();
        $crawler = $client->request('GET', '/fr/trimestres');
        $form = $crawler->selectButton('Créer un Google Sheet vierge')->form();
        $client->submit($form);
        $crawler = $client->followRedirect();

        self::assertSelectorTextContains('h1', $next->label());
        self::assertSelectorTextContains('.g-flash', 'est prêt');
        self::assertCount(\count($next->saturdays()), $crawler->filter('.g-week'));

        // Iris and Jules are known to germ, but not yet for sound.
        $sheets = static::getContainer()->get(FakeSheets::class);
        $sheets->type((string) array_key_first($sheets->names), 'C9', "IRIS\nJULES");
        $client->submit($crawler->selectButton('Synchroniser')->form());
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Iris', $crawler->filter('.g-week')->first()->text());
        self::assertSelectorTextContains('section[aria-labelledby=to-handle]', 'Iris n’a pas le rôle Sonorisation');

        // The same form sent again does not create a second file.
        $client->submit($form);
        $client->followRedirect();
        self::assertSelectorTextContains('.g-flash.is-error', 'a déjà un Google Sheet');
        self::assertCount(1, $sheets->names);
    }

    public function testChosenDepartmentsAreWrittenInTheBlankSheet(): void
    {
        $client = $this->connected();
        $crawler = $client->request('GET', '/fr/parametres');
        $form = $crawler->selectButton('Enregistrer les départements')->form();
        self::assertSame('LITURGIE', Given::field($form, 'departments[LECTURE BIBLIQUE]')->getValue());
        $client->submit($form, [
            'departments[SONORISATION]' => ' Multimédia ',
            'departments[LECTURE BIBLIQUE]' => '',
            'departments[MERCREDI 19H30]' => 'Prière',
        ]);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'Départements enregistrés');
        self::assertSame('MULTIMÉDIA', Given::field($crawler->selectButton('Enregistrer les départements')->form(), 'departments[SONORISATION]')->getValue());

        $crawler = $client->request('GET', '/fr/trimestres');
        $next = static::getContainer()->get(QuarterGenerator::class)->upcomingPeriod();
        $client->submit($crawler->selectButton('Créer un Google Sheet vierge')->form());

        $sheets = static::getContainer()->get(FakeSheets::class);
        $values = $sheets->read((string) array_key_first($sheets->names));
        self::assertSame(['MULTIMÉDIA', 'SONORISATION'], [$values[8][0], $values[8][1]]);
        self::assertSame('CORPS PASTORAL', $values[14][0]);
        self::assertEmpty($values[15][0] ?? null, 'nothing in the first cell of this row');
        self::assertSame('PRIÈRE', $values[24][0]);
    }

    public function testInvalidAddressRefused(): void
    {
        $client = $this->connected();
        $crawler = $client->request('GET', '/fr/trimestres');
        $client->submit($crawler->selectButton('Relier et importer')->form(['label' => 'T1', 'address' => 'n’importe quoi']));
        $client->followRedirect();

        self::assertSelectorTextContains('.g-flash', 'choisissez le Google Sheet');
    }
}
