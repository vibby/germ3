<?php

namespace App\Tests\Planning;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Tests\Support\BaseVide;
use App\Tests\Support\FauxSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SynchroniseurTest extends KernelTestCase
{
    use BaseVide;

    private const ID = 'sheet-de-test-0000000000';

    private EntityManagerInterface $em;
    private FauxSheets $sheets;
    private Synchroniseur $synchro;
    private \App\Entity\Quarter $trimestre;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        $this->connaitreLesBenevoles($this->em);
        $this->sheets = $c->get(FauxSheets::class);
        $this->sheets->fichiers[self::ID] = FauxSheets::planning();
        $this->synchro = $c->get(Synchroniseur::class);
        $this->trimestre = new \App\Entity\Quarter('Janvier – mars 2027', self::ID);
        $this->em->persist($this->trimestre);
        $this->em->flush();
    }

    /** @return array<string, list<string>> "date poste" => noms par position */
    private function planningEnBase(): array
    {
        $this->em->clear();
        $resultat = [];
        foreach ($this->em->getRepository(\App\Entity\Assignment::class)->findBy([], ['date' => 'ASC', 'position' => 'ASC']) as $a) {
            $resultat[$a->getDate()->format('Y-m-d').' '.$a->getDuty()->getKey()][] = $a->getPerson()?->getName() ?? '?'.$a->getNameInSheet();
        }
        ksort($resultat);

        return $resultat;
    }

    private function alertes(): array
    {
        return array_map(fn (\App\Entity\Alert $a) => $a->getMessage(), $this->em->getRepository(\App\Entity\Alert::class)->findAll());
    }

    public function testPremiereSynchroImporteLaGrilleEtDonneLesRoles(): void
    {
        $rapport = $this->synchro->tirer($this->trimestre);

        self::assertTrue($rapport->premiereSynchro);
        self::assertSame([], $rapport->changements);
        self::assertSame([
            '2027-01-02 diaporama' => ['FÉLIX'],
            '2027-01-02 sonorisation' => ['IRIS', 'JULES'],
            '2027-01-02 video' => ['GASPARD'],
            '2027-01-09 diaporama' => ['HUGO'],
            '2027-01-09 sonorisation' => ['JULES', 'KARL'],
            '2027-01-16 diaporama' => ['GASPARD'],
            '2027-01-16 sonorisation' => ['IRIS', 'HUGO'],
            '2027-01-16 video' => ['FÉLIX'],
        ], $this->planningEnBase());

        $hugo = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'HUGO']);
        self::assertEqualsCanonicalizing(['Diaporama', 'Sonorisation'], array_map(fn (\App\Entity\Role $r) => $r->getLabel(), $hugo->getRoles()));
        // L'entretien ne fait pas partie de la V1.
        self::assertSame([], $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'ALINE'])->getRoles());

        $trimestre = $this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId());
        self::assertSame(['2027-01-09' => ['retraite'], '2027-01-16' => ['sainte_cene']], $trimestre->getPrograms());
        self::assertNotNull($trimestre->getLastSync());
    }

    public function testDeuxiemeSynchroSansChangementNeFaitRien(): void
    {
        $this->synchro->tirer($this->trimestre);
        $rapport = $this->synchro->tirer($this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId()));

        self::assertSame([], $rapport->changements);
        self::assertSame([], $this->alertes());
    }

    public function testModificationDUnResponsableDansLeSheet(): void
    {
        $this->synchro->tirer($this->trimestre);
        $this->sheets->taper(self::ID, 'D9', "JULES\nIRIS");

        $rapport = $this->synchro->tirer($this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId()));

        self::assertCount(1, $rapport->changements);
        self::assertSame('2027-01-09', $rapport->changements[0]->date);
        self::assertSame('sonorisation', $rapport->changements[0]->poste->getKey());
        self::assertSame('KARL', $rapport->changements[0]->avant);
        self::assertSame('IRIS', $rapport->changements[0]->apres);
        self::assertSame(['JULES', 'IRIS'], $this->planningEnBase()['2027-01-09 sonorisation']);
    }

    public function testUnNomEnMoinsLibereLaPlace(): void
    {
        $this->synchro->tirer($this->trimestre);
        $this->sheets->taper(self::ID, 'C9', 'IRIS');

        $rapport = $this->synchro->tirer($this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId()));

        self::assertSame('JULES', $rapport->changements[0]->avant);
        self::assertNull($rapport->changements[0]->apres);
        self::assertSame(['IRIS'], $this->planningEnBase()['2027-01-02 sonorisation']);
    }

    public function testNomInconnuApresLaPremiereSynchroEstSignale(): void
    {
        $this->synchro->tirer($this->trimestre);
        $this->sheets->taper(self::ID, 'D8', "HUGO\nZOÉ");

        $rapport = $this->synchro->tirer($this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId()));

        self::assertCount(1, $rapport->alertes);
        self::assertStringContainsString('« ZOÉ » ne correspond à personne', $rapport->alertes[0]);
        self::assertSame([], $this->alertes());
        self::assertSame(['?ZOÉ'], $this->planningEnBase()['2027-01-09 video']);
        self::assertNull($this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'ZOÉ']));
    }

    public function testUnProgrammeDansUneCaseEstUneNote(): void
    {
        $this->synchro->tirer($this->trimestre);
        $this->sheets->taper(self::ID, 'D9', "Baptême\nJULES");

        $rapport = $this->synchro->tirer($this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId()));

        self::assertSame([], $rapport->alertes);
        $places = $this->em->getRepository(\App\Entity\Assignment::class)->findBy(['date' => new \DateTimeImmutable('2027-01-09'), 'position' => 0]);
        $sono = array_values(array_filter($places, fn (\App\Entity\Assignment $a) => 'sonorisation' === $a->getDuty()->getKey()))[0];
        self::assertTrue($sono->isNote());
        self::assertSame('Baptême', $sono->getNameInSheet());
        self::assertNull($sono->getPerson());
        self::assertSame(['?Baptême', 'JULES'], $this->planningEnBase()['2027-01-09 sonorisation']);
    }

    public function testUneCaseQuiDebordeAvecUneNoteDevientUneSeuleNote(): void
    {
        $this->synchro->tirer($this->trimestre);
        // Une case fusionnée sur la ligne diaporama et vidéo, écrite sur plusieurs lignes.
        $this->sheets->taper(self::ID, 'D8', "Assemblée\nrégionale\nOuest\nà\nRennes");

        $rapport = $this->synchro->tirer($this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId()));

        self::assertSame([], $rapport->alertes);
        $planning = $this->planningEnBase();
        self::assertSame(['?Assemblée régionale Ouest à Rennes'], $planning['2027-01-09 diaporama']);
        self::assertSame(['?Assemblée régionale Ouest à Rennes'], $planning['2027-01-09 video']);
    }

    public function testUnNomSuiviDeSonEgliseEntreParentheses(): void
    {
        $this->synchro->tirer($this->trimestre);
        $this->sheets->taper(self::ID, 'D9', "JULES\n(Plessé)\nIRIS");

        $rapport = $this->synchro->tirer($this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId()));

        self::assertSame([], $rapport->alertes);
        self::assertSame(['JULES', 'IRIS'], $this->planningEnBase()['2027-01-09 sonorisation']);
    }

    public function testAuPremierImportUnNomInconnuNEstJamaisCree(): void
    {
        $this->sheets->taper(self::ID, 'D9', "JULES P.\nJULES G.");
        $this->sheets->taper(self::ID, 'D8', "HUGO\nGASPAR");
        $personnes = $this->em->getRepository(\App\Entity\Person::class)->count([]);

        $rapport = $this->synchro->tirer($this->trimestre);

        self::assertTrue($rapport->premiereSynchro);
        self::assertCount(3, $rapport->alertes);
        self::assertStringContainsString('« JULES P. »', $rapport->alertes[0]);
        $planning = $this->planningEnBase();
        self::assertSame(['?GASPAR'], $planning['2027-01-09 video']);
        // Deux initiales différentes : ce n'est pas Jules.
        self::assertSame(['?JULES P.', '?JULES G.'], $planning['2027-01-09 sonorisation']);
        self::assertSame($personnes, $this->em->getRepository(\App\Entity\Person::class)->count([]));
    }

    public function testUneVarianteSansAccentEstLaMemePersonne(): void
    {
        $this->synchro->tirer($this->trimestre);

        $felix = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'FÉLIX']);
        self::assertSame('FÉLIX', $felix->getName());
        self::assertSame(['FELIX'], $felix->getAlias());
        self::assertCount(1, array_filter(
            $this->em->getRepository(\App\Entity\Person::class)->findAll(),
            fn (\App\Entity\Person $p) => $p->answersTo('Felix'),
        ));
    }

    public function testUnAliasEstReconnu(): void
    {
        $this->synchro->tirer($this->trimestre);
        $felix = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'FÉLIX']);
        $felix->addAlias('Féfé');
        $this->em->flush();
        $this->sheets->taper(self::ID, 'D8', "HUGO\nFéfé");

        $this->synchro->tirer($this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId()));

        self::assertSame(['FÉLIX'], $this->planningEnBase()['2027-01-09 video']);
        self::assertSame([], $this->alertes());
    }

    public function testLAgentRemplaceDansLeSheetQuandPersonneNYATouche(): void
    {
        $this->synchro->tirer($this->trimestre);
        $karl = $this->trouverAffectation('2027-01-09', 'sonorisation', 1);
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);

        self::assertTrue($this->synchro->remplacer($karl, $iris));

        self::assertSame([[self::ID, 'D9', "JULES\nIRIS"]], $this->sheets->ecritures);
        $this->em->clear();
        $affectation = $this->trouverAffectation('2027-01-09', 'sonorisation', 1);
        self::assertSame('IRIS', $affectation->getPerson()->getName());
        self::assertSame(Statut::Confirme, $affectation->getStatus());
        self::assertSame(\App\Entity\Assignment::BY_AGENT, $affectation->getModifiedBy());

        // La synchro suivante ne voit pas sa propre écriture comme un changement.
        $rapport = $this->synchro->tirer($this->em->find(\App\Entity\Quarter::class, $this->trimestre->getId()));
        self::assertSame([], $rapport->changements);
    }

    public function testConflitLaModificationDuResponsableLEmporte(): void
    {
        $this->synchro->tirer($this->trimestre);
        $karl = $this->trouverAffectation('2027-01-09', 'sonorisation', 1);
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        // Pendant ce temps, un responsable a déjà mis Hugo à la place de Karl.
        $this->sheets->taper(self::ID, 'D9', "JULES\nHUGO");

        self::assertFalse($this->synchro->remplacer($karl, $iris));

        self::assertSame([], $this->sheets->ecritures);
        self::assertSame(['JULES', 'HUGO'], $this->planningEnBase()['2027-01-09 sonorisation']);
        self::assertStringContainsString('le Sheet a été modifié entre-temps', $this->alertes()[0]);
    }

    public function testUnePersonneSansLePosteEstSignaleeEtNePeutPasRemplacer(): void
    {
        $this->synchro->tirer($this->trimestre);
        // Gaspard ne fait que la projection.
        $this->sheets->taper(self::ID, 'D9', "JULES\nGASPARD");

        $rapport = $this->synchro->tirer($this->trimestre);

        self::assertStringContainsString('GASPARD n’a pas ce rôle', $rapport->alertes[0]);
        self::assertSame(['JULES', 'GASPARD'], $this->planningEnBase()['2027-01-09 sonorisation']);

        $jules = $this->trouverAffectation('2027-01-09', 'sonorisation', 0);
        $gaspard = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'GASPARD']);
        $this->expectException(\DomainException::class);
        $this->synchro->remplacer($jules, $gaspard);
    }

    public function testUnTiretLaisseLeDiaporamaLibre(): void
    {
        $this->synchro->tirer($this->trimestre);
        $this->sheets->taper(self::ID, 'C8', "-\nGASPARD");

        $rapport = $this->synchro->tirer($this->trimestre);

        self::assertCount(1, $rapport->changements);
        $planning = $this->planningEnBase();
        self::assertArrayNotHasKey('2027-01-02 diaporama', $planning);
        self::assertSame(['GASPARD'], $planning['2027-01-02 video']);
    }

    public function testRemplacerDansUneCasePartageeGardeLAutrePoste(): void
    {
        $this->synchro->tirer($this->trimestre);
        $personnes = $this->em->getRepository(\App\Entity\Person::class);

        self::assertTrue($this->synchro->remplacer($this->trouverAffectation('2027-01-02', 'video', 0), $personnes->findOneBy(['name' => 'FÉLIX'])));
        // La case a changé, mais pas de la main d'un responsable : pas de conflit pour l'autre poste.
        self::assertTrue($this->synchro->remplacer($this->trouverAffectation('2027-01-02', 'diaporama', 0), $personnes->findOneBy(['name' => 'HUGO'])));

        self::assertSame([[self::ID, 'C8', "FÉLIX\nFÉLIX"], [self::ID, 'C8', "HUGO\nFÉLIX"]], $this->sheets->ecritures);
        self::assertSame([], $this->synchro->tirer($this->trimestre)->changements);
    }

    private function trouverAffectation(string $date, string $poste, int $position): \App\Entity\Assignment
    {
        return $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy([
            'date' => new \DateTimeImmutable($date), 'duty' => $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => $poste]), 'position' => $position,
        ]);
    }
}
