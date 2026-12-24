<?php

namespace App\Tests\Planning;

use App\Entity\Affectation;
use App\Entity\Alerte;
use App\Entity\Personne;
use App\Entity\Trimestre;
use App\Planning\Role;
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
    private Trimestre $trimestre;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        $this->sheets = $c->get(FauxSheets::class);
        $this->sheets->fichiers[self::ID] = FauxSheets::planning();
        $this->synchro = $c->get(Synchroniseur::class);
        $this->trimestre = new Trimestre('Janvier – mars 2027', self::ID);
        $this->em->persist($this->trimestre);
        $this->em->flush();
    }

    /** @return array<string, list<string>> "date role" => noms par position */
    private function planningEnBase(): array
    {
        $this->em->clear();
        $resultat = [];
        foreach ($this->em->getRepository(Affectation::class)->findBy([], ['date' => 'ASC', 'role' => 'ASC', 'position' => 'ASC']) as $a) {
            $resultat[$a->getDate()->format('Y-m-d').' '.$a->getRole()->value][] = $a->getPersonne()?->getNom() ?? '?'.$a->getNomDansLeSheet();
        }

        return $resultat;
    }

    private function alertes(): array
    {
        return array_map(fn (Alerte $a) => $a->getMessage(), $this->em->getRepository(Alerte::class)->findAll());
    }

    public function testPremiereSynchroImporteLaGrilleEtCreeLesPersonnes(): void
    {
        $rapport = $this->synchro->tirer($this->trimestre);

        self::assertTrue($rapport->premiereSynchro);
        self::assertSame([], $rapport->changements);
        self::assertSame([
            '2027-01-02 projection_video' => ['FÉLIX', 'GASPARD'],
            '2027-01-02 sonorisation' => ['IRIS', 'JULES'],
            '2027-01-09 projection_video' => ['HUGO'],
            '2027-01-09 sonorisation' => ['JULES', 'KARL'],
            '2027-01-16 projection_video' => ['GASPARD', 'FÉLIX'],
            '2027-01-16 sonorisation' => ['IRIS', 'HUGO'],
        ], $this->planningEnBase());

        $hugo = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'HUGO']);
        self::assertEqualsCanonicalizing(['projection_video', 'sonorisation'], $hugo->getRoles());
        // L'entretien ne fait pas partie de la V1.
        self::assertNull($this->em->getRepository(Personne::class)->findOneBy(['nom' => 'ALINE']));

        $trimestre = $this->em->find(Trimestre::class, $this->trimestre->getId());
        self::assertSame(['2027-01-09' => ['retraite'], '2027-01-16' => ['sainte_cene']], $trimestre->getProgrammes());
        self::assertNotNull($trimestre->getDerniereSynchro());
    }

    public function testDeuxiemeSynchroSansChangementNeFaitRien(): void
    {
        $this->synchro->tirer($this->trimestre);
        $rapport = $this->synchro->tirer($this->em->find(Trimestre::class, $this->trimestre->getId()));

        self::assertSame([], $rapport->changements);
        self::assertSame([], $this->alertes());
    }

    public function testModificationDUnResponsableDansLeSheet(): void
    {
        $this->synchro->tirer($this->trimestre);
        $this->sheets->taper(self::ID, 'D9', "JULES\nIRIS");

        $rapport = $this->synchro->tirer($this->em->find(Trimestre::class, $this->trimestre->getId()));

        self::assertCount(1, $rapport->changements);
        self::assertSame('2027-01-09', $rapport->changements[0]->date);
        self::assertSame(Role::Sonorisation, $rapport->changements[0]->role);
        self::assertSame('KARL', $rapport->changements[0]->avant);
        self::assertSame('IRIS', $rapport->changements[0]->apres);
        self::assertSame(['JULES', 'IRIS'], $this->planningEnBase()['2027-01-09 sonorisation']);
    }

    public function testUnNomEnMoinsLibereLaPlace(): void
    {
        $this->synchro->tirer($this->trimestre);
        $this->sheets->taper(self::ID, 'C9', 'IRIS');

        $rapport = $this->synchro->tirer($this->em->find(Trimestre::class, $this->trimestre->getId()));

        self::assertSame('JULES', $rapport->changements[0]->avant);
        self::assertNull($rapport->changements[0]->apres);
        self::assertSame(['IRIS'], $this->planningEnBase()['2027-01-02 sonorisation']);
    }

    public function testNomInconnuApresLaPremiereSynchroDeclencheUneAlerte(): void
    {
        $this->synchro->tirer($this->trimestre);
        $this->sheets->taper(self::ID, 'D8', "HUGO\nZOÉ");

        $rapport = $this->synchro->tirer($this->em->find(Trimestre::class, $this->trimestre->getId()));

        self::assertCount(1, $rapport->alertes);
        self::assertStringContainsString('« ZOÉ » ne correspond à personne', $this->alertes()[0]);
        self::assertSame(['HUGO', '?ZOÉ'], $this->planningEnBase()['2027-01-09 projection_video']);
        self::assertNull($this->em->getRepository(Personne::class)->findOneBy(['nom' => 'ZOÉ']));
    }

    public function testUneVarianteSansAccentEstLaMemePersonne(): void
    {
        $this->synchro->tirer($this->trimestre);

        $felix = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'FÉLIX']);
        self::assertSame('FÉLIX', $felix->getNom());
        self::assertSame(['FELIX'], $felix->getAlias());
        self::assertCount(1, array_filter(
            $this->em->getRepository(Personne::class)->findAll(),
            fn (Personne $p) => $p->repondA('Felix'),
        ));
    }

    public function testUnAliasEstReconnu(): void
    {
        $this->synchro->tirer($this->trimestre);
        $felix = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'FÉLIX']);
        $felix->ajouterAlias('Féfé');
        $this->em->flush();
        $this->sheets->taper(self::ID, 'D8', "HUGO\nFéfé");

        $this->synchro->tirer($this->em->find(Trimestre::class, $this->trimestre->getId()));

        self::assertSame(['HUGO', 'FÉLIX'], $this->planningEnBase()['2027-01-09 projection_video']);
        self::assertSame([], $this->alertes());
    }

    public function testLAgentRemplaceDansLeSheetQuandPersonneNYATouche(): void
    {
        $this->synchro->tirer($this->trimestre);
        $karl = $this->trouverAffectation('2027-01-09', Role::Sonorisation, 1);
        $iris = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'IRIS']);

        self::assertTrue($this->synchro->remplacer($karl, $iris));

        self::assertSame([[self::ID, 'D9', "JULES\nIRIS"]], $this->sheets->ecritures);
        $this->em->clear();
        $affectation = $this->trouverAffectation('2027-01-09', Role::Sonorisation, 1);
        self::assertSame('IRIS', $affectation->getPersonne()->getNom());
        self::assertSame(Statut::Confirme, $affectation->getStatut());
        self::assertSame(Affectation::PAR_AGENT, $affectation->getModifieePar());

        // La synchro suivante ne voit pas sa propre écriture comme un changement.
        $rapport = $this->synchro->tirer($this->em->find(Trimestre::class, $this->trimestre->getId()));
        self::assertSame([], $rapport->changements);
    }

    public function testConflitLaModificationDuResponsableLEmporte(): void
    {
        $this->synchro->tirer($this->trimestre);
        $karl = $this->trouverAffectation('2027-01-09', Role::Sonorisation, 1);
        $iris = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'IRIS']);
        // Pendant ce temps, un responsable a déjà mis Hugo à la place de Karl.
        $this->sheets->taper(self::ID, 'D9', "JULES\nHUGO");

        self::assertFalse($this->synchro->remplacer($karl, $iris));

        self::assertSame([], $this->sheets->ecritures);
        self::assertSame(['JULES', 'HUGO'], $this->planningEnBase()['2027-01-09 sonorisation']);
        self::assertStringContainsString('le Sheet a été modifié entre-temps', $this->alertes()[0]);
    }

    private function trouverAffectation(string $date, Role $role, int $position): Affectation
    {
        return $this->em->getRepository(Affectation::class)->findOneBy([
            'date' => new \DateTimeImmutable($date), 'role' => $role, 'position' => $position,
        ]);
    }
}
