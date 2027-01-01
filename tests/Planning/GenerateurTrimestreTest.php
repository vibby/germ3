<?php

namespace App\Tests\Planning;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\Quarter;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Tests\Support\BaseVide;
use App\Tests\Support\FauxSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GenerateurTrimestreTest extends KernelTestCase
{
    use BaseVide;

    private const ID = 'sheet-de-test-0000000000';

    private EntityManagerInterface $em;
    private FauxSheets $sheets;
    private QuarterGenerator $generator;
    private \App\Entity\Quarter $source;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->sheets = $c->get(FauxSheets::class);
        $this->sheets->files[self::ID] = FauxSheets::schedule();
        // Un événement fusionné sur deux lignes dans la grille, et le titre fusionné.
        $this->sheets->merges[self::ID] = [
            ['startRowIndex' => 0, 'endRowIndex' => 1, 'startColumnIndex' => 1, 'endColumnIndex' => 5],
            ['startRowIndex' => 8, 'endRowIndex' => 10, 'startColumnIndex' => 3, 'endColumnIndex' => 4],
        ];
        $this->generator = $c->get(QuarterGenerator::class);
        $this->source = new \App\Entity\Quarter('T1 2027', self::ID);
        $this->em->persist($this->source);
        $this->em->flush();
        $c->get(Synchronizer::class)->pull($this->source);
    }

    public function testPeriodes(): void
    {
        self::assertSame('Avril – juin 2027', QuarterPeriod::containing('2027-01-16')->next()->label());
        self::assertSame('Janvier – mars 2027', QuarterPeriod::containing('2026-12-26')->next()->label());
        self::assertSame('PLANNING-2027-T3-JUILLET-AOUT-SEPTEMBRE', (new QuarterPeriod(2027, 3))->fileName());
        self::assertSame('PLANNING OCTOBRE NOVEMBRE DÉCEMBRE 2026', (new QuarterPeriod(2026, 4))->sheetTitle());
        self::assertCount(13, (new QuarterPeriod(2027, 2))->saturdays());
        // Le 1er juillet 2028 est un samedi : 14 samedis.
        self::assertCount(14, (new QuarterPeriod(2028, 3))->saturdays());
        self::assertSame('2028-07-01', (new QuarterPeriod(2028, 3))->saturdays()[0]);
    }

    public function testUnTrimestreEstProcheDeuxMoisAvant(): void
    {
        $april = new QuarterPeriod(2027, 2);

        self::assertFalse($april->isNear(new \DateTimeImmutable('2027-01-31')));
        self::assertTrue($april->isNear(new \DateTimeImmutable('2027-02-01')));
        self::assertTrue($april->isNear(new \DateTimeImmutable('2027-05-01')));
    }

    public function testGenereLeSheetDuTrimestreSuivant(): void
    {
        $new = $this->generator->generate($this->source);

        self::assertSame('Avril – juin 2027', $new->getLabel());
        self::assertSame('PLANNING-2027-T2-AVRIL-MAI-JUIN', $this->sheets->names[$new->getSpreadsheetId()]);
        self::assertCount(13, $new->getSaturdays());
        self::assertSame('2027-04-03', $new->getSaturdays()[0]);
        self::assertSame('2027-06-26', $new->getSaturdays()[12]);

        $values = $this->sheets->read($new->getSpreadsheetId());
        // Titre, responsables et libellés gardés.
        self::assertSame('PLANNING AVRIL MAI JUIN 2027', $values[1][1]);
        self::assertSame('RESP', $values[8][0]);
        self::assertSame('SONORISATION', $values[8][1]);
        // Grille vidée, y compris sous le culte.
        self::assertSame('', $values[8][2]);
        self::assertSame('', $values[4][2]);
        self::assertSame('', $values[14][2]);
        // Dimanches et mercredis recalés sur les nouveaux samedis ; la date isolée effacée.
        self::assertSame(FauxSheets::serial('2027-04-04'), $values[13][2]);
        self::assertSame(FauxSheets::serial('2027-04-07'), $values[15][2]);
        self::assertSame(FauxSheets::serial('2027-06-30'), $values[15][14]);
        self::assertSame('', $values[16][3]);
        // La grille fusionnée est défaite, pas le titre.
        $undone = array_column(array_column($this->sheets->requests, 'unmergeCells'), 'range');
        self::assertCount(1, $undone);
        self::assertSame(8, $undone[0]['startRowIndex']);
        // Rien d'importé : la grille est vide.
        self::assertSame(0, $this->em->getRepository(\App\Entity\Assignment::class)->count(['quarter' => $new]));
    }

    public function testAjouteUneColonneQuandIlYAUnSamediDePlus(): void
    {
        $source = new \App\Entity\Quarter('T2 2028', 'sheet-de-test-2028-0000000');
        $grid = FauxSheets::schedule();
        // Trois samedis d'avril 2028 à la place de ceux de janvier 2027.
        $grid[3][2] = FauxSheets::serial('2028-04-01');
        $grid[3][3] = FauxSheets::serial('2028-04-08');
        $grid[3][4] = FauxSheets::serial('2028-04-15');
        $this->sheets->files[$source->getSpreadsheetId()] = $grid;
        $this->em->persist($source);
        $this->em->flush();
        static::getContainer()->get(Synchronizer::class)->pull($source);

        $new = $this->generator->generate($source);

        self::assertSame('Juillet – septembre 2028', $new->getLabel());
        self::assertCount(14, $new->getSaturdays());
        $values = $this->sheets->read($new->getSpreadsheetId());
        self::assertSame(FauxSheets::serial('2028-09-30'), $values[3][15]);
        self::assertSame('SONORISATION', $values[8][1]);
    }

    public function testProchainePeriodeSauteLesTrimestresDejaRelies(): void
    {
        // Le premier trimestre 2027 est déjà relié.
        self::assertSame('2027-T2', $this->generator->upcomingPeriod(new \DateTimeImmutable('2026-12-24'))->code());
        self::assertSame('2026-T4', $this->generator->upcomingPeriod(new \DateTimeImmutable('2026-09-30'))->code());
    }

    public function testCreeUnSheetViergeQuiServiraDeModele(): void
    {
        // 14 samedis.
        $new = $this->generator->generateBlank(new QuarterPeriod(2028, 3));

        $id = $new->getSpreadsheetId();
        self::assertSame('PLANNING-2028-T3-JUILLET-AOUT-SEPTEMBRE', $this->sheets->names[$id]);
        self::assertSame((new QuarterPeriod(2028, 3))->saturdays(), $new->getSaturdays());
        self::assertSame('PLANNING JUILLET AOÛT SEPTEMBRE 2028', $this->sheets->read($id)[1][1]);
        self::assertSame(0, $this->em->getRepository(\App\Entity\Assignment::class)->count(['quarter' => $new]));
        // La grille habituelle, avec les dates de la semaine.
        $values = $this->sheets->read($id);
        self::assertSame('ENTRETIEN', $values[4][1]);
        self::assertSame("SABBAT\nAPRÈS-MIDI", $values[20][1]);
        self::assertSame(FauxSheets::serial('2028-07-02'), $values[22][2]);
        self::assertSame(FauxSheets::serial('2028-07-05'), $values[24][2]);
        // Les deux lignes de postes sont reconnues.
        self::assertSame(0, $this->em->getRepository(\App\Entity\Alert::class)->count(['quarter' => $new]));

        $following = $this->generator->generate($new);
        self::assertSame('Octobre – décembre 2028', $following->getLabel());
        self::assertSame(0, $this->em->getRepository(\App\Entity\Alert::class)->count(['quarter' => $following]));
        $values = $this->sheets->read($following->getSpreadsheetId());
        self::assertSame(FauxSheets::serial('2028-10-08'), $values[22][2]);
        self::assertSame('Version', $values[27][6]);
    }

    public function testPreparerGardeLeBasDePage(): void
    {
        $grid = FauxSheets::schedule();
        $grid[] = [];
        $grid[] = [null, 'RÉUNION', 'code inventé'];
        $this->sheets->files[self::ID] = $grid;
        $this->sheets->merges[self::ID][] = ['startRowIndex' => 18, 'endRowIndex' => 19, 'startColumnIndex' => 3, 'endColumnIndex' => 5];

        $values = $this->sheets->read($this->generator->generate($this->source)->getSpreadsheetId());

        self::assertSame('code inventé', $values[18][2]);
        self::assertSame('', $values[14][2]);
        self::assertCount(1, array_filter(array_column($this->sheets->requests, 'unmergeCells')));
    }

    public function testRefuseUnSheetViergePourUnTrimestreDejaRelie(): void
    {
        $this->expectExceptionMessage('existe déjà');
        $this->generator->generateBlank(new QuarterPeriod(2027, 1));
    }

    public function testRefuseDeGenererDeuxFois(): void
    {
        $this->generator->generate($this->source);

        $this->expectExceptionMessage('existe déjà');
        $this->generator->generate($this->em->find(\App\Entity\Quarter::class, $this->source->getId()));
    }
}
