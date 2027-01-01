<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\Event;
use App\Entity\Venue;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Cycle\QuarterCycle;
use App\Planning\Availability\Availabilities;
use App\Planning\Filling\Proposal;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class RemplissageTest extends WebTestCase
{
    use BaseVide;
    use Connexion;
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FauxSheets $sheets;
    private \App\Entity\Quarter $quarter;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        self::mockTime('2026-12-24 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->sheets = $c->get(FauxSheets::class);
        $duties = [];
        foreach ($this->em->getRepository(\App\Entity\Duty::class)->findAll() as $duty) {
            $duties[$duty->getKey()] = $duty;
        }
        foreach ([
            'IRIS' => ['sonorisation'], 'JULES' => ['sonorisation'], 'KARL' => ['sonorisation'], 'LÉA' => ['sonorisation'], 'MONA' => ['sonorisation', 'video'], 'NILS' => ['sonorisation', 'diaporama'],
            'FÉLIX' => ['diaporama'], 'GASPARD' => ['diaporama', 'video'], 'HUGO' => ['diaporama'], 'OLGA' => ['video'], 'JEAN PAUL' => ['video'], 'ALINE' => [],
        ] as $name => $keys) {
            $person = new \App\Entity\Person($name);
            $person->setRoles(array_map(fn (string $key) => $duties[$key]->getRole(), $keys));
            $this->em->persist($person);
        }
        $this->em->flush();
        $this->quarter = $c->get(QuarterGenerator::class)->generateBlank(new QuarterPeriod(2027, 1));
    }

    private function sync(): void
    {
        static::getContainer()->get(Synchronizer::class)->pull($this->em->find(\App\Entity\Quarter::class, $this->quarter->getId()));
    }

    /** @return array<string, list<string>> date => noms */
    private function byDate(): array
    {
        $this->em->clear();
        $result = [];
        foreach ($this->em->getRepository(\App\Entity\Assignment::class)->findBy([], ['date' => 'ASC']) as $a) {
            self::assertTrue($a->getPerson()->canTakeDuty($a->getDuty()));
            $result[$a->getDate()->format('Y-m-d')][] = $a->getPerson()->getName();
        }

        return $result;
    }

    public function testRemplitLeTrimestre(): void
    {
        $id = $this->quarter->getSpreadsheetId();
        // Déjà choisi par un responsable le 9 janvier.
        $this->sheets->type($id, 'D9', 'IRIS');
        $this->sync();

        $crawler = $this->client->request('GET', '/planning');
        $crawler = $this->client->click($crawler->selectLink('Proposer un remplissage')->link());
        self::assertResponseIsSuccessful();
        self::assertSame(51, $crawler->filter('select')->count());
        self::assertCount(1, $this->byDate(), 'L’aperçu n’écrit rien.');
        $form = $crawler->selectButton('Écrire dans le Google Sheet')->form();
        $this->client->submit($form);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', '51 place(s) remplie(s)');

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
        self::assertStringStartsWith("IRIS\n", $this->sheets->read($id)[8][3]);

        // Le Sheet relu donne exactement le même planning.
        $report = static::getContainer()->get(Synchronizer::class)->pull($this->em->find(\App\Entity\Quarter::class, $this->quarter->getId()));
        self::assertSame([], $report->changes);
        self::assertSame([], $report->alerts);

        // Un deuxième envoi ne change rien, et il n'y a plus rien à proposer.
        $sheet = $this->sheets->read($id);
        $this->client->submit($form);
        self::assertSame($sheet, $this->sheets->read($id));
        $this->client->request('GET', '/planning');
        self::assertSelectorTextNotContains('main', 'Proposer un remplissage');
    }

    public function testUnTrimestreDelieVitDansGerm(): void
    {
        $id = $this->quarter->getSpreadsheetId();
        $this->sheets->type($id, 'D9', 'IRIS');
        $this->sync();

        $crawler = $this->client->request('GET', '/planning');
        $this->client->submit($crawler->selectButton('Délier janvier – mars 2027')->form());
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'délié de son Google Sheet');
        self::assertSelectorTextContains('main', 'ne vit plus que dans germ');
        self::assertSelectorNotExists('a[href*="docs.google.com"]');
        self::assertCount(0, $crawler->filter('button:contains("Synchroniser")'));
        $quarter = $this->em->find(\App\Entity\Quarter::class, $this->quarter->getId());
        self::assertFalse($quarter->isLinked());
        self::assertSame(['2027-01-09' => ['IRIS']], $this->byDate(), 'Le planning est gardé.');

        // Le Sheet n'est plus lu.
        $this->sheets->type($id, 'D16', 'JULES');
        $this->sync();
        self::assertSame(['2027-01-09' => ['IRIS']], $this->byDate());

        // Le remplissage s'enregistre dans germ seulement.
        $sheet = $this->sheets->read($id);
        $crawler = $this->client->request('GET', '/planning');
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

        // Relier un autre fichier : il devient la source du planning.
        $this->sheets->files['autre-sheet-00000000000'] = $sheet;
        $link = function (string $address) {
            $crawler = $this->client->request('GET', '/planning');
            $this->client->request('POST', $crawler->filter('#relier-sheet form')->attr('action'), [
                '_token' => $crawler->filter('#relier-sheet input[name="_token"]')->attr('value'),
                'address' => $address,
            ]);

            return $this->client->followRedirect();
        };
        // Un fichier illisible : rien ne change.
        $link('sheet-absent-0000000000');
        self::assertSelectorTextContains('.is-error', 'Ce Google Sheet n’est pas relié : sa lecture a échoué');
        self::assertFalse($this->em->find(\App\Entity\Quarter::class, $this->quarter->getId())->isLinked());

        $crawler = $link('autre-sheet-00000000000');
        self::assertSelectorTextContains('.is-success', 'est relié au nouveau Google Sheet');
        self::assertCount(1, $crawler->filter('button:contains("Synchroniser")'));
        self::assertSame('autre-sheet-00000000000', $this->em->find(\App\Entity\Quarter::class, $this->quarter->getId())->getSpreadsheetId());
        $byDate = $this->byDate();
        self::assertSame(['2027-01-09' => ['IRIS']], $byDate, 'Le contenu du fichier remplace le planning.');
    }

    public function testRespecteCeQuUnResponsableVientDEcrire(): void
    {
        $id = $this->quarter->getSpreadsheetId();
        $form = $this->client->request('GET', '/remplissage/'.$this->quarter->getId())->selectButton('Écrire dans le Google Sheet')->form();
        // Pendant l'aperçu, quelqu'un remplit la case du 2 janvier.
        $this->sheets->type($id, 'C9', "KARL\nLÉA");
        $this->client->submit($form);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.is-success', '50 place(s) remplie(s) dans le Google Sheet. 2 laissée(s) de côté');
        self::assertSame("KARL\nLÉA", $this->sheets->read($id)[8][2]);
    }

    public function testChoixModifiesAvantDEcrire(): void
    {
        $id = $this->quarter->getSpreadsheetId();
        $find = fn (string $className, array $criteriaList) => (string) $this->em->getRepository($className)->findOneBy($criteriaList)->getId();
        [$slideshow, $video] = [$find(\App\Entity\Duty::class, ['key' => 'diaporama']), $find(\App\Entity\Duty::class, ['key' => 'video'])];
        $form = $this->client->request('GET', '/remplissage/'.$this->quarter->getId())->selectButton('Écrire dans le Google Sheet')->form();
        // Le 2 : personne au diaporama. Le 9 : un prénom composé, seul dans la case.
        foreach (['2027-01-02' => 'OLGA', '2027-01-09' => 'JEAN PAUL'] as $date => $name) {
            $form["choice[$date][$slideshow][0]"]->setValue('');
            $form["choice[$date][$video][0]"]->setValue($find(\App\Entity\Person::class, ['name' => $name]));
        }
        $this->client->submit($form);

        self::assertSame("-\nOLGA", $this->sheets->read($id)[7][2]);
        self::assertSame("-\nJEAN PAUL", $this->sheets->read($id)[7][3]);
        $this->sync();
        self::assertContains('JEAN PAUL', $this->byDate()['2027-01-09']);
    }

    public function testNiSamediPasseNiRetraite(): void
    {
        self::mockTime('2027-01-10 12:00');
        // Une retraite le 16 janvier.
        $this->sheets->type($this->quarter->getSpreadsheetId(), 'E10', "RETRAITE\nSPIRITUELLE");
        $this->sync();

        $rows = $this->client->request('GET', '/remplissage/'.$this->quarter->getId())->filter('.g-proposal h2')->each(fn ($h) => $h->text());

        self::assertCount(10, $rows);
        self::assertSame('Samedi 23 janv.', $rows[0]);
    }

    /** Toutes les personnes ayant le poste Sono disent ne pas être disponibles ce samedi ; Iris jamais. */
    private function reply(): void
    {
        $availabilities = static::getContainer()->get(Availabilities::class);
        $period = new QuarterPeriod(2027, 1);
        $all = $period->saturdays();
        foreach ($this->em->getRepository(\App\Entity\Person::class)->findAll() as $person) {
            if ('IRIS' === $person->getName()) {
                $availabilities->answer($person, $period, []);
            } elseif (\in_array($person->getName(), ['JULES', 'KARL', 'LÉA', 'MONA', 'NILS'], true)) {
                $availabilities->answer($person, $period, array_values(array_diff($all, ['2027-01-16'])));
            }
        }
    }

    public function testLaPropositionRespecteLesDisponibilites(): void
    {
        $this->reply();
        $soundDuty = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'sonorisation'])->getId();

        $proposal = static::getContainer()->get(Proposal::class)->propose($this->quarter, new \DateTimeImmutable('2026-12-24'));

        foreach ($proposal as $date => $byDuty) {
            foreach (array_merge(...array_values($byDuty)) as $person) {
                self::assertNotSame('IRIS', $person?->getName(), 'Iris n’est disponible aucun samedi.');
            }
        }
        self::assertSame([null], array_unique($proposal['2027-01-16'][$soundDuty]), 'Personne n’est libre pour la sono le 16 janvier.');
        self::assertNotNull($proposal['2027-01-23'][$soundDuty][0], 'Sans réponse ou disponible : proposé.');
    }

    public function testOnEviteLesSamedisPasEncoreSurs(): void
    {
        // Pour la sono du 16 janvier, seuls Iris et Jules restent possibles, et Jules n'est pas sûr.
        $availabilities = static::getContainer()->get(Availabilities::class);
        $period = new QuarterPeriod(2027, 1);
        $all = $period->saturdays();
        $soundDuty = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'sonorisation'])->getId();
        $slots = \count(static::getContainer()->get(Proposal::class)->propose($this->quarter, new \DateTimeImmutable('2026-12-24'))['2027-01-16'][$soundDuty] ?? []);
        foreach ($this->em->getRepository(\App\Entity\Person::class)->findAll() as $person) {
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

    public function testChaqueEvenementASesDatesEtLesPersonnesDeSonLieu(): void
    {
        $event = fn (string $label) => $this->em->getRepository(\App\Entity\Event::class)->findOneBy(['label' => $label]);
        $brouzils = new \App\Entity\Duty($event('Culte des Brouzils'), 'musique_brouzils', 'Musique', 'MUSIQUE LES BROUZILS', 1, 10);
        $sunday = new \App\Entity\Duty($event('Dimanche'), 'dimanche', 'Activité du dimanche', 'EN SEMAINE', 1, 11);
        $this->em->persist($brouzils);
        $this->em->persist($sunday);
        $venue = $this->em->getRepository(\App\Entity\Venue::class)->findOneBy(['name' => 'Les Brouzils']);
        foreach ($this->em->getRepository(\App\Entity\Person::class)->findAll() as $person) {
            match ($person->getName()) {
                // Aline est des Brouzils ; Olga, de Nantes, a coché le poste mais n'y sera pas proposée.
                'ALINE' => [$person->setVenue($venue), $person->addDuty($brouzils)],
                'OLGA' => [$person->addDuty($brouzils), $person->addDuty($sunday)],
                default => null,
            };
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

        // Au remplissage, le nom va dans la colonne du samedi, sous la ligne « EN SEMAINE ».
        $first = array_key_first(array_filter($proposal, fn ($byDuty) => isset($byDuty[$sunday->getId()])));
        static::getContainer()->get(Synchronizer::class)->fill($this->quarter, [$first => [$sunday->getId() => [$this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'OLGA'])]]]);
        $this->em->clear();
        $assignment = $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy(['duty' => $sunday->getId()]);
        self::assertSame($first, $assignment->getDate()->format('Y-m-d'));
        $read = (new \App\Planning\Grid\GridReader())->read($this->sheets->read($this->quarter->getSpreadsheetId()), [$this->em->find(\App\Entity\Duty::class, $sunday->getId())]);
        self::assertSame('OLGA', $read->text($this->em->find(\App\Entity\Duty::class, $sunday->getId()), (new \DateTimeImmutable($first))->modify('-1 day')->format('Y-m-d')));
    }

    public function testUnRoleSertDansChaqueLieu(): void
    {
        $event = fn (string $label) => $this->em->getRepository(\App\Entity\Event::class)->findOneBy(['label' => $label]);
        $venue = fn (string $name) => $this->em->getRepository(\App\Entity\Venue::class)->findOneBy(['name' => $name]);
        $northLoire = new \App\Entity\Duty($event('Culte de Nord Loire'), 'parole_nord', 'Prise de parole', 'PRÉDICATION NORD LOIRE', 1, 20);
        $brouzils = new \App\Entity\Duty($event('Culte des Brouzils'), 'parole_brouzils', $northLoire->getRole(), 'PRÉDICATION LES BROUZILS', 1, 21);
        $this->em->persist($northLoire);
        $this->em->persist($brouzils);
        foreach (['PAUL' => 'Nord Loire', 'RUTH' => 'Les Brouzils'] as $name => $l) {
            $person = new \App\Entity\Person($name);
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
        // Un seul rôle « Prise de parole » ; chacun est proposé dans son lieu.
        self::assertSame(['parole_nord' => ['PAUL'], 'parole_brouzils' => ['RUTH']], array_map('array_keys', $proposed));
    }

    public function testLesPostesDesAutresEvenementsTrouventLeurLigne(): void
    {
        $event = fn (string $label) => $this->em->getRepository(\App\Entity\Event::class)->findOneBy(['label' => $label]);
        $duties = [
            new \App\Entity\Duty($event('Culte de Nord Loire'), 'a', 'Prise de parole', 'PRÉDICATION NORD LOIRE'),
            new \App\Entity\Duty($event('Culte des Brouzils'), 'b', 'Prise de parole', 'PRÉDICATION LES BROUZILS'),
            new \App\Entity\Duty($event('Culte des Brouzils'), 'c', 'Musique', 'MUSIQUE LES BROUZILS'),
            new \App\Entity\Duty($event('Samedi après-midi'), 'd', 'Programme de l’après-midi', 'SABBAT APRÈS-MIDI'),
            new \App\Entity\Duty($event('Dimanche'), 'e', 'Activité du dimanche', 'EN SEMAINE'),
            new \App\Entity\Duty($event('Mercredi soir'), 'f', 'Réunion du mercredi', 'MERCREDI*'),
        ];

        // Le Sheet vierge que germ génère : chaque poste a sa ligne, distincte des autres.
        $read = (new \App\Planning\Grid\GridReader())->read($this->sheets->read($this->quarter->getSpreadsheetId()), $duties);

        self::assertSame(['a', 'b', 'c', 'd', 'e', 'f'], array_keys($read->rows));
        self::assertCount(6, array_unique($read->rows));
        // Dimanche et mercredi : la ligne des noms est sous celle des dates.
        self::assertGreaterThan($read->rows['d'], $read->rows['e']);
        self::assertGreaterThan($read->rows['e'], $read->rows['f']);
    }

    public function testLEtapeJ15RemplitLeSheetEtSignaleLesPlacesVides(): void
    {
        $this->reply();

        $summary = static::getContainer()->get(QuarterCycle::class)->launch('planning', new QuarterPeriod(2027, 1));

        self::assertMatchesRegularExpression('/^\d+ place\(s\) remplie\(s\) dans le Google Sheet\./', $summary);
        self::assertStringContainsString('samedi 16 janv. (sono', $summary);
        $byDate = $this->byDate();
        self::assertNotEmpty($byDate['2027-01-23']);
        self::assertNotContains('IRIS', array_merge(...array_values($byDate)));
        $alerts = $this->em->getRepository(\App\Entity\Alert::class)->findAll();
        self::assertCount(1, $alerts);
        self::assertStringContainsString('samedi 16 janv.', $alerts[0]->getMessage());
    }
}
