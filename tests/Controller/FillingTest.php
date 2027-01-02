<?php

namespace App\Tests\Controller;

use App\Entity\Alert;
use App\Entity\Assignment;
use App\Entity\Duty;
use App\Entity\Event;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Entity\Venue;
use App\Planning\Availability\Availabilities;
use App\Planning\Cycle\QuarterCycle;
use App\Planning\Filling\Proposal;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Planning\Sync\Synchronizer;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeSheets;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class FillingTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FakeSheets $sheets;
    private Quarter $quarter;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        self::mockTime('2026-12-24 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->sheets = $c->get(FakeSheets::class);
        $duties = [];
        foreach ($this->em->getRepository(Duty::class)->findAll() as $duty) {
            $duties[$duty->getKey()] = $duty;
        }
        foreach ([
            'IRIS' => ['sonorisation'], 'JULES' => ['sonorisation'], 'KARL' => ['sonorisation'], 'LÉA' => ['sonorisation'], 'MONA' => ['sonorisation', 'video'], 'NILS' => ['sonorisation', 'diaporama'],
            'FÉLIX' => ['diaporama'], 'GASPARD' => ['diaporama', 'video'], 'HUGO' => ['diaporama'], 'OLGA' => ['video'], 'JEAN PAUL' => ['video'], 'ALINE' => [],
        ] as $name => $keys) {
            $person = new Person($name);
            $person->setRoles(array_map(fn (string $key) => $duties[$key]->getRole(), $keys));
            $this->em->persist($person);
        }
        $this->em->flush();
        $this->quarter = $c->get(QuarterGenerator::class)->generateBlank(new QuarterPeriod(2027, 1));
    }

    private function sync(): void
    {
        static::getContainer()->get(Synchronizer::class)->pull(Given::found($this->em->find(Quarter::class, $this->quarter->getId())));
    }

    /** @return array<string, list<string>> date => noms */
    private function byDate(): array
    {
        $this->em->clear();
        $result = [];
        foreach ($this->em->getRepository(Assignment::class)->findBy([], ['date' => 'ASC']) as $a) {
            self::assertTrue(Given::found($a->getPerson())->canTakeDuty($a->getDuty()));
            $result[$a->getDate()->format('Y-m-d')][] = Given::found($a->getPerson())->getName();
        }

        return $result;
    }

    public function testFillsTheQuarter(): void
    {
        $id = $this->quarter->getSpreadsheetId();
        // Already chosen by a coordinator on 9 January.
        $this->sheets->type($id, 'D9', 'IRIS');
        $this->sync();

        $crawler = $this->client->request('GET', '/fr/planning');
        $crawler = $this->client->click($crawler->selectLink('Proposer un remplissage')->link());
        self::assertResponseIsSuccessful();
        self::assertCount(51, $crawler->filter('select'));
        self::assertCount(1, $this->byDate(), 'L’aperçu n’écrit rien.');
        $form = $crawler->selectButton('Écrire dans le Google Sheet')->form();
        $this->client->submit($form);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', '51 place(s) remplie(s)');
        // In the history: 51 names placed by the coordinator, on the schedule.
        $history = static::getContainer()->get(\App\Repository\ScheduleChangeRepository::class)->latest();
        $placed = array_filter($history, fn (\App\Entity\ScheduleChange $c) => 'schedule' === $c->getChannel()->value && '' === $c->getBefore());
        self::assertCount(51, $placed);
        self::assertSame(['admin'], array_values(array_unique(array_map(fn (\App\Entity\ScheduleChange $c) => $c->getActor(), $placed))));

        $byDate = $this->byDate();
        self::assertCount(13, $byDate);
        $count = [];
        $before = [];
        foreach ($byDate as $names) {
            self::assertCount(4, array_unique($names), 'Une seule place par samedi.');
            self::assertSame([], array_intersect($names, $before), 'Jamais deux samedis de suite.');
            $before = $names;
            foreach ($names as $name) {
                $count[$name] = ($count[$name] ?? 0) + 1;
            }
        }
        self::assertCount(11, $count);
        self::assertLessThanOrEqual(2, max($count) - min($count));
        self::assertStringStartsWith("IRIS\n", Given::string($this->sheets->read($id)[8][3]));

        // The Sheet read again gives exactly the same schedule.
        $report = static::getContainer()->get(Synchronizer::class)->pull(Given::found($this->em->find(Quarter::class, $this->quarter->getId())));
        self::assertSame([], $report->changes);
        self::assertSame([], $report->alerts);

        // A second submission changes nothing, and there is nothing left to propose.
        $sheet = $this->sheets->read($id);
        $this->client->submit($form);
        self::assertSame($sheet, $this->sheets->read($id));
        $this->client->request('GET', '/fr/planning');
        self::assertSelectorTextNotContains('main', 'Proposer un remplissage');
    }

    public function testAnUnlinkedQuarterLivesInGerm(): void
    {
        $id = $this->quarter->getSpreadsheetId();
        $this->sheets->type($id, 'D9', 'IRIS');
        $this->sync();

        $crawler = $this->client->request('GET', '/fr/planning');
        $this->client->submit($crawler->selectButton('Délier janvier – mars 2027')->form());
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'délié de son Google Sheet');
        self::assertSelectorTextContains('main', 'ne vit plus que dans germ');
        self::assertSelectorNotExists('a[href*="docs.google.com"]');
        self::assertCount(0, $crawler->filter('button:contains("Synchroniser")'));
        $quarter = Given::found($this->em->find(Quarter::class, $this->quarter->getId()));
        self::assertFalse($quarter->isLinked());
        self::assertSame(['2027-01-09' => ['IRIS']], $this->byDate(), 'Le planning est gardé.');

        // The Sheet is no longer read.
        $this->sheets->type($id, 'D16', 'JULES');
        $this->sync();
        self::assertSame(['2027-01-09' => ['IRIS']], $this->byDate());

        // The filling is saved in germ only.
        $sheet = $this->sheets->read($id);
        $crawler = $this->client->request('GET', '/fr/planning');
        $crawler = $this->client->click($crawler->selectLink('Proposer un remplissage')->link());
        $this->client->submit($crawler->selectButton('Enregistrer le planning')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', '51 place(s) remplie(s) dans le planning');
        self::assertSame($sheet, $this->sheets->read($id), 'Rien n’est écrit dans le fichier.');
        $byDate = $this->byDate();
        self::assertCount(13, $byDate);
        foreach ($byDate as $names) {
            self::assertCount(4, array_unique($names));
        }
        self::assertContains('IRIS', $byDate['2027-01-09']);

        // Linking another file: it becomes the schedule's source.
        $this->sheets->files['autre-sheet-00000000000'] = $sheet;
        $link = function (string $address) {
            $crawler = $this->client->request('GET', '/fr/planning');
            $this->client->request('POST', Given::found($crawler->filter('#link-sheet form')->attr('action')), [
                '_token' => $crawler->filter('#link-sheet input[name="_token"]')->attr('value'),
                'address' => $address,
            ]);

            return $this->client->followRedirect();
        };
        // An unreadable file: nothing changes.
        $link('sheet-absent-0000000000');
        self::assertSelectorTextContains('.is-error', 'Ce Google Sheet n’est pas relié : sa lecture a échoué');
        self::assertFalse(Given::found($this->em->find(Quarter::class, $this->quarter->getId()))->isLinked());

        $crawler = $link('autre-sheet-00000000000');
        self::assertSelectorTextContains('.is-success', 'est relié au nouveau Google Sheet');
        self::assertCount(1, $crawler->filter('button:contains("Synchroniser")'));
        self::assertSame('autre-sheet-00000000000', Given::found($this->em->find(Quarter::class, $this->quarter->getId()))->getSpreadsheetId());
        $byDate = $this->byDate();
        self::assertSame(['2027-01-09' => ['IRIS']], $byDate, 'Le contenu du fichier remplace le planning.');
    }

    public function testRespectsWhatACoordinatorJustWrote(): void
    {
        $id = $this->quarter->getSpreadsheetId();
        $form = $this->client->request('GET', '/fr/remplissage/'.$this->quarter->getId())->selectButton('Écrire dans le Google Sheet')->form();
        // During the preview, someone fills the cell of 2 January.
        $this->sheets->type($id, 'C9', "KARL\nLÉA");
        $this->client->submit($form);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.is-success', '50 place(s) remplie(s) dans le Google Sheet. 2 laissée(s) de côté');
        self::assertSame("KARL\nLÉA", $this->sheets->read($id)[8][2]);
    }

    public function testChoicesChangedBeforeWriting(): void
    {
        $id = $this->quarter->getSpreadsheetId();
        $find = fn (string $key) => (string) Given::found($this->em->getRepository(Duty::class)->findOneBy(['key' => $key]))->getId();
        [$slideshow, $video] = [$find('diaporama'), $find('video')];
        $form = $this->client->request('GET', '/fr/remplissage/'.$this->quarter->getId())->selectButton('Écrire dans le Google Sheet')->form();
        // On the 2nd: nobody on slides. On the 9th: a compound first name, alone in the cell.
        foreach (['2027-01-02' => 'OLGA', '2027-01-09' => 'JEAN PAUL'] as $date => $name) {
            Given::field($form, "choice[$date][$slideshow][0]")->setValue('');
            Given::field($form, "choice[$date][$video][0]")->setValue((string) Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => $name]))->getId());
        }
        $this->client->submit($form);

        self::assertSame("-\nOLGA", $this->sheets->read($id)[7][2]);
        self::assertSame("-\nJEAN PAUL", $this->sheets->read($id)[7][3]);
        $this->sync();
        self::assertContains('JEAN PAUL', $this->byDate()['2027-01-09']);
    }

    public function testNeitherPastSaturdayNorRetreat(): void
    {
        self::mockTime('2027-01-10 12:00');
        // A retreat on 16 January.
        $this->sheets->type($this->quarter->getSpreadsheetId(), 'E10', "RETRAITE\nSPIRITUELLE");
        $this->sync();

        $rows = $this->client->request('GET', '/fr/remplissage/'.$this->quarter->getId())->filter('.g-proposal h2')->each(fn ($h) => $h->text());

        self::assertCount(10, $rows);
        self::assertSame('Samedi 23 janv.', $rows[0]);
    }

    /** All the people with the Sound duty say they are not available that Saturday; Iris never. */
    private function reply(): void
    {
        $availabilities = static::getContainer()->get(Availabilities::class);
        $period = new QuarterPeriod(2027, 1);
        $all = $period->saturdays();
        foreach ($this->em->getRepository(Person::class)->findAll() as $person) {
            if ('IRIS' === $person->getName()) {
                $availabilities->answer($person, $period, []);
            } elseif (\in_array($person->getName(), ['JULES', 'KARL', 'LÉA', 'MONA', 'NILS'], true)) {
                $availabilities->answer($person, $period, array_values(array_diff($all, ['2027-01-16'])));
            }
        }
    }

    public function testTheProposalRespectsAvailability(): void
    {
        $this->reply();
        $soundDuty = Given::found(Given::found($this->em->getRepository(Duty::class)->findOneBy(['key' => 'sonorisation']))->getId());

        $proposal = static::getContainer()->get(Proposal::class)->propose($this->quarter, new \DateTimeImmutable('2026-12-24'));

        foreach ($proposal as $date => $byDuty) {
            foreach (array_merge(...array_values($byDuty)) as $person) {
                self::assertNotSame('IRIS', $person?->getName(), 'Iris n’est disponible aucun samedi.');
            }
        }
        self::assertSame([null], array_values(array_unique(array_map(fn (?Person $p) => $p?->getName(), $proposal['2027-01-16'][$soundDuty]))), 'Personne n’est libre pour la sono le 16 janvier.');
        self::assertNotNull($proposal['2027-01-23'][$soundDuty][0], 'Sans réponse ou disponible : proposé.');
    }

    public function testSaturdaysNotYetSureAreAvoided(): void
    {
        // For sound on 16 January, only Iris and Jules remain possible, and Jules is not sure.
        $availabilities = static::getContainer()->get(Availabilities::class);
        $period = new QuarterPeriod(2027, 1);
        $all = $period->saturdays();
        $soundDuty = Given::found(Given::found($this->em->getRepository(Duty::class)->findOneBy(['key' => 'sonorisation']))->getId());
        $slots = \count(static::getContainer()->get(Proposal::class)->propose($this->quarter, new \DateTimeImmutable('2026-12-24'))['2027-01-16'][$soundDuty] ?? []);
        foreach ($this->em->getRepository(Person::class)->findAll() as $person) {
            match ($person->getName()) {
                'IRIS' => $availabilities->answer($person, $period, $all),
                'JULES' => $availabilities->answer($person, $period, array_values(array_diff($all, ['2027-01-16'])), ['2027-01-16']),
                default => $availabilities->answer($person, $period, array_values(array_diff($all, ['2027-01-16']))),
            };
        }

        $proposed = array_map(fn ($p) => $p?->getName(), static::getContainer()->get(Proposal::class)->propose($this->quarter, new \DateTimeImmutable('2026-12-24'))['2027-01-16'][$soundDuty]);

        self::assertContains('IRIS', $proposed, 'Disponible : prise en premier.');
        if ($slots > 1) {
            self::assertContains('JULES', $proposed, 'Pas sûr, mais seul possible pour la deuxième place.');
        } else {
            self::assertNotContains('JULES', $proposed);
        }
    }

    public function testEachEventHasItsDatesAndThePeopleOfItsVenue(): void
    {
        $event = fn (string $label) => $this->em->getRepository(Event::class)->findOneBy(['label' => $label]);
        $brouzils = new Duty(Given::found($event('Culte des Brouzils')), 'musique_brouzils', 'Musique', 'MUSIQUE LES BROUZILS', 1, 10);
        $sunday = new Duty(Given::found($event('Dimanche')), 'dimanche', 'Activité du dimanche', 'EN SEMAINE', 1, 11);
        $this->em->persist($brouzils);
        $this->em->persist($sunday);
        $venue = $this->em->getRepository(Venue::class)->findOneBy(['name' => 'Les Brouzils']);
        foreach ($this->em->getRepository(Person::class)->findAll() as $person) {
            // Aline is from Les Brouzils; Olga, from Nantes, ticked the duty but will not be offered there.
            if ('ALINE' === $person->getName()) {
                $person->setVenue($venue);
                $person->addDuty($brouzils);
            }
            if ('OLGA' === $person->getName()) {
                $person->addDuty($brouzils);
                $person->addDuty($sunday);
            }
        }
        $this->em->flush();

        $proposal = static::getContainer()->get(Proposal::class)->propose($this->quarter, new \DateTimeImmutable('2026-12-24'));

        $forBrouzils = $forSunday = [];
        foreach ($proposal as $date => $byDuty) {
            foreach ($byDuty[$brouzils->getId()] ?? [] as $p) {
                $forBrouzils[$p?->getName()] = true;
            }
            if (isset($byDuty[$sunday->getId()])) {
                $forSunday[] = (new \DateTimeImmutable($date))->format('l');
            }
        }
        self::assertSame(['ALINE'], array_keys($forBrouzils));
        self::assertNotEmpty($forSunday);
        self::assertSame(['Sunday'], array_values(array_unique($forSunday)));

        // When filling, the name goes in the Saturday's column, under the "EN SEMAINE" row.
        $first = array_key_first(array_filter($proposal, fn ($byDuty) => isset($byDuty[$sunday->getId()])));
        static::getContainer()->get(Synchronizer::class)->fill($this->quarter, [$first => [Given::found($sunday->getId()) => [Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'OLGA']))]]]);
        $this->em->clear();
        $assignment = Given::found($this->em->getRepository(Assignment::class)->findOneBy(['duty' => $sunday->getId()]));
        self::assertSame($first, $assignment->getDate()->format('Y-m-d'));
        $read = (new \App\Planning\Grid\GridReader())->read($this->sheets->read($this->quarter->getSpreadsheetId()), [Given::found($this->em->find(Duty::class, $sunday->getId()))]);
        self::assertSame('OLGA', $read->text(Given::found($this->em->find(Duty::class, $sunday->getId())), (new \DateTimeImmutable($first))->modify('-1 day')->format('Y-m-d')));
    }

    public function testARoleServesInEachVenue(): void
    {
        $event = fn (string $label) => $this->em->getRepository(Event::class)->findOneBy(['label' => $label]);
        $venue = fn (string $name) => $this->em->getRepository(Venue::class)->findOneBy(['name' => $name]);
        $northLoire = new Duty(Given::found($event('Culte de Nord Loire')), 'parole_nord', 'Prise de parole', 'PRÉDICATION NORD LOIRE', 1, 20);
        $brouzils = new Duty(Given::found($event('Culte des Brouzils')), 'parole_brouzils', $northLoire->getRole(), 'PRÉDICATION LES BROUZILS', 1, 21);
        $this->em->persist($northLoire);
        $this->em->persist($brouzils);
        foreach (['PAUL' => 'Nord Loire', 'RUTH' => 'Les Brouzils'] as $name => $l) {
            $person = new Person($name);
            $person->setVenue($venue($l));
            $person->addRole($northLoire->getRole());
            $this->em->persist($person);
        }
        $this->em->flush();

        $proposal = static::getContainer()->get(Proposal::class)->propose($this->quarter, new \DateTimeImmutable('2026-12-24'));

        $proposed = [];
        foreach ($proposal as $byDuty) {
            foreach ([$northLoire, $brouzils] as $duty) {
                foreach ($byDuty[$duty->getId()] ?? [] as $p) {
                    $proposed[$duty->getKey()][$p?->getName()] = true;
                }
            }
        }
        // A single "Prise de parole" role; each person is offered in their venue.
        self::assertSame(['parole_nord' => ['PAUL'], 'parole_brouzils' => ['RUTH']], array_map('array_keys', $proposed));
    }

    public function testTheDutiesOfOtherEventsFindTheirRow(): void
    {
        $event = fn (string $label) => $this->em->getRepository(Event::class)->findOneBy(['label' => $label]);
        $duties = [
            new Duty(Given::found($event('Culte de Nord Loire')), 'a', 'Prise de parole', 'PRÉDICATION NORD LOIRE'),
            new Duty(Given::found($event('Culte des Brouzils')), 'b', 'Prise de parole', 'PRÉDICATION LES BROUZILS'),
            new Duty(Given::found($event('Culte des Brouzils')), 'c', 'Musique', 'MUSIQUE LES BROUZILS'),
            new Duty(Given::found($event('Samedi après-midi')), 'd', 'Programme de l’après-midi', 'SABBAT APRÈS-MIDI'),
            new Duty(Given::found($event('Dimanche')), 'e', 'Activité du dimanche', 'EN SEMAINE'),
            new Duty(Given::found($event('Mercredi soir')), 'f', 'Réunion du mercredi', 'MERCREDI*'),
        ];

        // The blank Sheet germ generates: each duty has its row, distinct from the others.
        $read = (new \App\Planning\Grid\GridReader())->read($this->sheets->read($this->quarter->getSpreadsheetId()), $duties);

        self::assertSame(['a', 'b', 'c', 'd', 'e', 'f'], array_keys($read->rows));
        self::assertCount(6, array_unique($read->rows));
        // Sunday and Wednesday: the names row is under the dates row.
        self::assertGreaterThan($read->rows['d'], $read->rows['e']);
        self::assertGreaterThan($read->rows['e'], $read->rows['f']);
    }

    public function testTheD15StepFillsTheSheetAndFlagsEmptySlots(): void
    {
        $this->reply();

        $summary = static::getContainer()->get(QuarterCycle::class)->launch('planning', new QuarterPeriod(2027, 1));

        self::assertMatchesRegularExpression('/^\d+ place\(s\) remplie\(s\) dans le Google Sheet\./', $summary);
        self::assertStringContainsString('samedi 16 janv. (sono', $summary);
        $byDate = $this->byDate();
        self::assertNotEmpty($byDate['2027-01-23']);
        self::assertNotContains('IRIS', array_merge(...array_values($byDate)));
        $alerts = $this->em->getRepository(Alert::class)->findAll();
        self::assertCount(1, $alerts);
        self::assertStringContainsString('samedi 16 janv.', $alerts[0]->getMessage());

        // On the schedule, each coordinator reads it in the page's language, with the date in it.
        $this->client->request('GET', '/en/schedule');
        self::assertSelectorTextContains('[aria-labelledby="to-handle"]', 'Automatic filling: nobody is available for Saturday 16 Jan (sonorisation)');
        $this->client->request('GET', '/fr/planning');
        self::assertSelectorTextContains('[aria-labelledby="to-handle"]', 'Remplissage automatique : personne n’est disponible pour samedi 16 janv.');
    }
}
