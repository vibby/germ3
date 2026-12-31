<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\Event;
use App\Entity\Venue;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Cycle\CycleTrimestre;
use App\Planning\Disponibilites\Disponibilites;
use App\Planning\Remplissage\Proposition;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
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
    private \App\Entity\Quarter $trimestre;

    protected function setUp(): void
    {
        $this->client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        self::mockTime('2026-12-24 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        $this->sheets = $c->get(FauxSheets::class);
        $postes = [];
        foreach ($this->em->getRepository(\App\Entity\Duty::class)->findAll() as $poste) {
            $postes[$poste->getKey()] = $poste;
        }
        foreach ([
            'IRIS' => ['sonorisation'], 'JULES' => ['sonorisation'], 'KARL' => ['sonorisation'], 'LÉA' => ['sonorisation'], 'MONA' => ['sonorisation', 'video'], 'NILS' => ['sonorisation', 'diaporama'],
            'FÉLIX' => ['diaporama'], 'GASPARD' => ['diaporama', 'video'], 'HUGO' => ['diaporama'], 'OLGA' => ['video'], 'JEAN PAUL' => ['video'], 'ALINE' => [],
        ] as $nom => $cles) {
            $personne = new \App\Entity\Person($nom);
            $personne->setRoles(array_map(fn (string $cle) => $postes[$cle]->getRole(), $cles));
            $this->em->persist($personne);
        }
        $this->em->flush();
        $this->trimestre = $c->get(GenerateurTrimestre::class)->genererVierge(new PeriodeTrimestre(2027, 1));
    }

    private function synchroniser(): void
    {
        static::getContainer()->get(Synchroniseur::class)->tirer($this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId()));
    }

    /** @return array<string, list<string>> date => noms */
    private function parDate(): array
    {
        $this->em->clear();
        $resultat = [];
        foreach ($this->em->getRepository(\App\Entity\Assignment::class)->findBy([], ['date' => 'ASC']) as $a) {
            self::assertTrue($a->getPerson()->canTakeDuty($a->getDuty()));
            $resultat[$a->getDate()->format('Y-m-d')][] = $a->getPerson()->getName();
        }

        return $resultat;
    }

    public function testRemplitLeTrimestre(): void
    {
        $id = $this->trimestre->getSpreadsheetId();
        // Déjà choisi par un responsable le 9 janvier.
        $this->sheets->taper($id, 'D9', 'IRIS');
        $this->synchroniser();

        $crawler = $this->client->request('GET', '/planning');
        $crawler = $this->client->click($crawler->selectLink('Proposer un remplissage')->link());
        self::assertResponseIsSuccessful();
        self::assertSame(51, $crawler->filter('select')->count());
        self::assertCount(1, $this->parDate(), 'L’aperçu n’écrit rien.');
        $formulaire = $crawler->selectButton('Écrire dans le Google Sheet')->form();
        $this->client->submit($formulaire);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-succes', '51 place(s) remplie(s)');

        $parDate = $this->parDate();
        self::assertCount(13, $parDate);
        $nombre = [];
        $avant = [];
        foreach ($parDate as $noms) {
            self::assertCount(4, array_unique($noms), 'Une seule place par samedi.');
            self::assertSame([], array_intersect($noms, $avant), 'Jamais deux samedis de suite.');
            $avant = $noms;
            foreach ($noms as $nom) {
                $nombre[$nom] = ($nombre[$nom] ?? 0) + 1;
            }
        }
        self::assertCount(11, $nombre);
        self::assertLessThanOrEqual(2, max($nombre) - min($nombre));
        self::assertStringStartsWith("IRIS\n", $this->sheets->lire($id)[8][3]);

        // Le Sheet relu donne exactement le même planning.
        $rapport = static::getContainer()->get(Synchroniseur::class)->tirer($this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId()));
        self::assertSame([], $rapport->changements);
        self::assertSame([], $rapport->alertes);

        // Un deuxième envoi ne change rien, et il n'y a plus rien à proposer.
        $feuille = $this->sheets->lire($id);
        $this->client->submit($formulaire);
        self::assertSame($feuille, $this->sheets->lire($id));
        $this->client->request('GET', '/planning');
        self::assertSelectorTextNotContains('main', 'Proposer un remplissage');
    }

    public function testUnTrimestreDelieVitDansGerm(): void
    {
        $id = $this->trimestre->getSpreadsheetId();
        $this->sheets->taper($id, 'D9', 'IRIS');
        $this->synchroniser();

        $crawler = $this->client->request('GET', '/planning');
        $this->client->submit($crawler->selectButton('Délier janvier – mars 2027')->form());
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.is-succes', 'délié de son Google Sheet');
        self::assertSelectorTextContains('main', 'ne vit plus que dans germ');
        self::assertSelectorNotExists('a[href*="docs.google.com"]');
        self::assertCount(0, $crawler->filter('button:contains("Synchroniser")'));
        $trimestre = $this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId());
        self::assertFalse($trimestre->isLinked());
        self::assertSame(['2027-01-09' => ['IRIS']], $this->parDate(), 'Le planning est gardé.');

        // Le Sheet n'est plus lu.
        $this->sheets->taper($id, 'D16', 'JULES');
        $this->synchroniser();
        self::assertSame(['2027-01-09' => ['IRIS']], $this->parDate());

        // Le remplissage s'enregistre dans germ seulement.
        $feuille = $this->sheets->lire($id);
        $crawler = $this->client->request('GET', '/planning');
        $crawler = $this->client->click($crawler->selectLink('Proposer un remplissage')->link());
        $this->client->submit($crawler->selectButton('Enregistrer le planning')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-succes', '51 place(s) remplie(s) dans le planning');
        self::assertSame($feuille, $this->sheets->lire($id), 'Rien n’est écrit dans le fichier.');
        $parDate = $this->parDate();
        self::assertCount(13, $parDate);
        foreach ($parDate as $noms) {
            self::assertCount(4, array_unique($noms));
        }
        self::assertContains('IRIS', $parDate['2027-01-09']);

        // Relier un autre fichier : il devient la source du planning.
        $this->sheets->fichiers['autre-sheet-00000000000'] = $feuille;
        $relier = function (string $adresse) {
            $crawler = $this->client->request('GET', '/planning');
            $this->client->request('POST', $crawler->filter('#relier-sheet form')->attr('action'), [
                '_token' => $crawler->filter('#relier-sheet input[name="_token"]')->attr('value'),
                'adresse' => $adresse,
            ]);

            return $this->client->followRedirect();
        };
        // Un fichier illisible : rien ne change.
        $relier('sheet-absent-0000000000');
        self::assertSelectorTextContains('.is-erreur', 'Ce Google Sheet n’est pas relié : sa lecture a échoué');
        self::assertFalse($this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId())->isLinked());

        $crawler = $relier('autre-sheet-00000000000');
        self::assertSelectorTextContains('.is-succes', 'est relié au nouveau Google Sheet');
        self::assertCount(1, $crawler->filter('button:contains("Synchroniser")'));
        self::assertSame('autre-sheet-00000000000', $this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId())->getSpreadsheetId());
        $parDate = $this->parDate();
        self::assertSame(['2027-01-09' => ['IRIS']], $parDate, 'Le contenu du fichier remplace le planning.');
    }

    public function testRespecteCeQuUnResponsableVientDEcrire(): void
    {
        $id = $this->trimestre->getSpreadsheetId();
        $formulaire = $this->client->request('GET', '/remplissage/'.$this->trimestre->getId())->selectButton('Écrire dans le Google Sheet')->form();
        // Pendant l'aperçu, quelqu'un remplit la case du 2 janvier.
        $this->sheets->taper($id, 'C9', "KARL\nLÉA");
        $this->client->submit($formulaire);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.is-succes', '50 place(s) remplie(s) dans le Google Sheet. 2 laissée(s) de côté');
        self::assertSame("KARL\nLÉA", $this->sheets->lire($id)[8][2]);
    }

    public function testChoixModifiesAvantDEcrire(): void
    {
        $id = $this->trimestre->getSpreadsheetId();
        $trouver = fn (string $classe, array $criteres) => (string) $this->em->getRepository($classe)->findOneBy($criteres)->getId();
        [$diaporama, $video] = [$trouver(\App\Entity\Duty::class, ['key' => 'diaporama']), $trouver(\App\Entity\Duty::class, ['key' => 'video'])];
        $formulaire = $this->client->request('GET', '/remplissage/'.$this->trimestre->getId())->selectButton('Écrire dans le Google Sheet')->form();
        // Le 2 : personne au diaporama. Le 9 : un prénom composé, seul dans la case.
        foreach (['2027-01-02' => 'OLGA', '2027-01-09' => 'JEAN PAUL'] as $date => $nom) {
            $formulaire["choix[$date][$diaporama][0]"]->setValue('');
            $formulaire["choix[$date][$video][0]"]->setValue($trouver(\App\Entity\Person::class, ['name' => $nom]));
        }
        $this->client->submit($formulaire);

        self::assertSame("-\nOLGA", $this->sheets->lire($id)[7][2]);
        self::assertSame("-\nJEAN PAUL", $this->sheets->lire($id)[7][3]);
        $this->synchroniser();
        self::assertContains('JEAN PAUL', $this->parDate()['2027-01-09']);
    }

    public function testNiSamediPasseNiRetraite(): void
    {
        self::mockTime('2027-01-10 12:00');
        // Une retraite le 16 janvier.
        $this->sheets->taper($this->trimestre->getSpreadsheetId(), 'E10', "RETRAITE\nSPIRITUELLE");
        $this->synchroniser();

        $lignes = $this->client->request('GET', '/remplissage/'.$this->trimestre->getId())->filter('.g-proposition h2')->each(fn ($h) => $h->text());

        self::assertCount(10, $lignes);
        self::assertSame('Samedi 23 janv.', $lignes[0]);
    }

    /** Toutes les personnes ayant le poste Sono disent ne pas être disponibles ce samedi ; Iris jamais. */
    private function repondre(): void
    {
        $disponibilites = static::getContainer()->get(Disponibilites::class);
        $periode = new PeriodeTrimestre(2027, 1);
        $tous = $periode->samedis();
        foreach ($this->em->getRepository(\App\Entity\Person::class)->findAll() as $personne) {
            if ('IRIS' === $personne->getName()) {
                $disponibilites->repondre($personne, $periode, []);
            } elseif (\in_array($personne->getName(), ['JULES', 'KARL', 'LÉA', 'MONA', 'NILS'], true)) {
                $disponibilites->repondre($personne, $periode, array_values(array_diff($tous, ['2027-01-16'])));
            }
        }
    }

    public function testLaPropositionRespecteLesDisponibilites(): void
    {
        $this->repondre();
        $sono = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'sonorisation'])->getId();

        $proposition = static::getContainer()->get(Proposition::class)->proposer($this->trimestre, new \DateTimeImmutable('2026-12-24'));

        foreach ($proposition as $date => $parPoste) {
            foreach (array_merge(...array_values($parPoste)) as $personne) {
                self::assertNotSame('IRIS', $personne?->getName(), 'Iris n’est disponible aucun samedi.');
            }
        }
        self::assertSame([null], array_unique($proposition['2027-01-16'][$sono]), 'Personne n’est libre pour la sono le 16 janvier.');
        self::assertNotNull($proposition['2027-01-23'][$sono][0], 'Sans réponse ou disponible : proposé.');
    }

    public function testOnEviteLesSamedisPasEncoreSurs(): void
    {
        // Pour la sono du 16 janvier, seuls Iris et Jules restent possibles, et Jules n'est pas sûr.
        $disponibilites = static::getContainer()->get(Disponibilites::class);
        $periode = new PeriodeTrimestre(2027, 1);
        $tous = $periode->samedis();
        $sono = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'sonorisation'])->getId();
        $places = \count(static::getContainer()->get(Proposition::class)->proposer($this->trimestre, new \DateTimeImmutable('2026-12-24'))['2027-01-16'][$sono] ?? []);
        foreach ($this->em->getRepository(\App\Entity\Person::class)->findAll() as $personne) {
            match ($personne->getName()) {
                'IRIS' => $disponibilites->repondre($personne, $periode, $tous),
                'JULES' => $disponibilites->repondre($personne, $periode, array_values(array_diff($tous, ['2027-01-16'])), ['2027-01-16']),
                default => $disponibilites->repondre($personne, $periode, array_values(array_diff($tous, ['2027-01-16']))),
            };
        }

        $proposes = array_map(fn ($p) => $p?->getName(), static::getContainer()->get(Proposition::class)->proposer($this->trimestre, new \DateTimeImmutable('2026-12-24'))['2027-01-16'][$sono]);

        self::assertContains('IRIS', $proposes, 'Disponible : prise en premier.');
        if ($places > 1) {
            self::assertContains('JULES', $proposes, 'Pas sûr, mais seul possible pour la deuxième place.');
        } else {
            self::assertNotContains('JULES', $proposes);
        }
    }

    public function testChaqueEvenementASesDatesEtLesPersonnesDeSonLieu(): void
    {
        $evenement = fn (string $libelle) => $this->em->getRepository(\App\Entity\Event::class)->findOneBy(['label' => $libelle]);
        $brouzils = new \App\Entity\Duty($evenement('Culte des Brouzils'), 'musique_brouzils', 'Musique', 'MUSIQUE LES BROUZILS', 1, 10);
        $dimanche = new \App\Entity\Duty($evenement('Dimanche'), 'dimanche', 'Activité du dimanche', 'EN SEMAINE', 1, 11);
        $this->em->persist($brouzils);
        $this->em->persist($dimanche);
        $lieu = $this->em->getRepository(\App\Entity\Venue::class)->findOneBy(['name' => 'Les Brouzils']);
        foreach ($this->em->getRepository(\App\Entity\Person::class)->findAll() as $personne) {
            match ($personne->getName()) {
                // Aline est des Brouzils ; Olga, de Nantes, a coché le poste mais n'y sera pas proposée.
                'ALINE' => [$personne->setVenue($lieu), $personne->addDuty($brouzils)],
                'OLGA' => [$personne->addDuty($brouzils), $personne->addDuty($dimanche)],
                default => null,
            };
        }
        $this->em->flush();

        $proposition = static::getContainer()->get(Proposition::class)->proposer($this->trimestre, new \DateTimeImmutable('2026-12-24'));

        $pourLesBrouzils = $pourLeDimanche = [];
        foreach ($proposition as $date => $parPoste) {
            foreach ($parPoste[$brouzils->getId()] ?? [] as $p) {
                $pourLesBrouzils[$p?->getName()] = true;
            }
            if (isset($parPoste[$dimanche->getId()])) {
                $pourLeDimanche[] = (new \DateTimeImmutable($date))->format('l');
            }
        }
        self::assertSame(['ALINE'], array_keys($pourLesBrouzils));
        self::assertNotEmpty($pourLeDimanche);
        self::assertSame(['Sunday'], array_values(array_unique($pourLeDimanche)));

        // Au remplissage, le nom va dans la colonne du samedi, sous la ligne « EN SEMAINE ».
        $premier = array_key_first(array_filter($proposition, fn ($parPoste) => isset($parPoste[$dimanche->getId()])));
        static::getContainer()->get(Synchroniseur::class)->remplir($this->trimestre, [$premier => [$dimanche->getId() => [$this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'OLGA'])]]]);
        $this->em->clear();
        $affectation = $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy(['duty' => $dimanche->getId()]);
        self::assertSame($premier, $affectation->getDate()->format('Y-m-d'));
        $lu = (new \App\Planning\Grille\LecteurGrille())->lire($this->sheets->lire($this->trimestre->getSpreadsheetId()), [$this->em->find(\App\Entity\Duty::class, $dimanche->getId())]);
        self::assertSame('OLGA', $lu->texte($this->em->find(\App\Entity\Duty::class, $dimanche->getId()), (new \DateTimeImmutable($premier))->modify('-1 day')->format('Y-m-d')));
    }

    public function testUnRoleSertDansChaqueLieu(): void
    {
        $evenement = fn (string $libelle) => $this->em->getRepository(\App\Entity\Event::class)->findOneBy(['label' => $libelle]);
        $lieu = fn (string $nom) => $this->em->getRepository(\App\Entity\Venue::class)->findOneBy(['name' => $nom]);
        $nordLoire = new \App\Entity\Duty($evenement('Culte de Nord Loire'), 'parole_nord', 'Prise de parole', 'PRÉDICATION NORD LOIRE', 1, 20);
        $brouzils = new \App\Entity\Duty($evenement('Culte des Brouzils'), 'parole_brouzils', $nordLoire->getRole(), 'PRÉDICATION LES BROUZILS', 1, 21);
        $this->em->persist($nordLoire);
        $this->em->persist($brouzils);
        foreach (['PAUL' => 'Nord Loire', 'RUTH' => 'Les Brouzils'] as $nom => $l) {
            $personne = new \App\Entity\Person($nom);
            $personne->setVenue($lieu($l));
            $personne->addRole($nordLoire->getRole());
            $this->em->persist($personne);
        }
        $this->em->flush();

        $proposition = static::getContainer()->get(Proposition::class)->proposer($this->trimestre, new \DateTimeImmutable('2026-12-24'));

        $proposes = [];
        foreach ($proposition as $parPoste) {
            foreach ([$nordLoire, $brouzils] as $poste) {
                foreach ($parPoste[$poste->getId()] ?? [] as $p) {
                    $proposes[$poste->getKey()][$p?->getName()] = true;
                }
            }
        }
        // Un seul rôle « Prise de parole » ; chacun est proposé dans son lieu.
        self::assertSame(['parole_nord' => ['PAUL'], 'parole_brouzils' => ['RUTH']], array_map('array_keys', $proposes));
    }

    public function testLesPostesDesAutresEvenementsTrouventLeurLigne(): void
    {
        $evenement = fn (string $libelle) => $this->em->getRepository(\App\Entity\Event::class)->findOneBy(['label' => $libelle]);
        $postes = [
            new \App\Entity\Duty($evenement('Culte de Nord Loire'), 'a', 'Prise de parole', 'PRÉDICATION NORD LOIRE'),
            new \App\Entity\Duty($evenement('Culte des Brouzils'), 'b', 'Prise de parole', 'PRÉDICATION LES BROUZILS'),
            new \App\Entity\Duty($evenement('Culte des Brouzils'), 'c', 'Musique', 'MUSIQUE LES BROUZILS'),
            new \App\Entity\Duty($evenement('Samedi après-midi'), 'd', 'Programme de l’après-midi', 'SABBAT APRÈS-MIDI'),
            new \App\Entity\Duty($evenement('Dimanche'), 'e', 'Activité du dimanche', 'EN SEMAINE'),
            new \App\Entity\Duty($evenement('Mercredi soir'), 'f', 'Réunion du mercredi', 'MERCREDI*'),
        ];

        // Le Sheet vierge que germ génère : chaque poste a sa ligne, distincte des autres.
        $lu = (new \App\Planning\Grille\LecteurGrille())->lire($this->sheets->lire($this->trimestre->getSpreadsheetId()), $postes);

        self::assertSame(['a', 'b', 'c', 'd', 'e', 'f'], array_keys($lu->lignes));
        self::assertCount(6, array_unique($lu->lignes));
        // Dimanche et mercredi : la ligne des noms est sous celle des dates.
        self::assertGreaterThan($lu->lignes['d'], $lu->lignes['e']);
        self::assertGreaterThan($lu->lignes['e'], $lu->lignes['f']);
    }

    public function testLEtapeJ15RemplitLeSheetEtSignaleLesPlacesVides(): void
    {
        $this->repondre();

        $resume = static::getContainer()->get(CycleTrimestre::class)->lancer('planning', new PeriodeTrimestre(2027, 1));

        self::assertMatchesRegularExpression('/^\d+ place\(s\) remplie\(s\) dans le Google Sheet\./', $resume);
        self::assertStringContainsString('samedi 16 janv. (sono', $resume);
        $parDate = $this->parDate();
        self::assertNotEmpty($parDate['2027-01-23']);
        self::assertNotContains('IRIS', array_merge(...array_values($parDate)));
        $alertes = $this->em->getRepository(\App\Entity\Alert::class)->findAll();
        self::assertCount(1, $alertes);
        self::assertStringContainsString('samedi 16 janv.', $alertes[0]->getMessage());
    }
}
