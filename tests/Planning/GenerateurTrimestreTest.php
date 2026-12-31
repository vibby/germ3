<?php

namespace App\Tests\Planning;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\Quarter;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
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
    private GenerateurTrimestre $generateur;
    private \App\Entity\Quarter $source;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        $this->sheets = $c->get(FauxSheets::class);
        $this->sheets->fichiers[self::ID] = FauxSheets::planning();
        // Un événement fusionné sur deux lignes dans la grille, et le titre fusionné.
        $this->sheets->fusions[self::ID] = [
            ['startRowIndex' => 0, 'endRowIndex' => 1, 'startColumnIndex' => 1, 'endColumnIndex' => 5],
            ['startRowIndex' => 8, 'endRowIndex' => 10, 'startColumnIndex' => 3, 'endColumnIndex' => 4],
        ];
        $this->generateur = $c->get(GenerateurTrimestre::class);
        $this->source = new \App\Entity\Quarter('T1 2027', self::ID);
        $this->em->persist($this->source);
        $this->em->flush();
        $c->get(Synchroniseur::class)->tirer($this->source);
    }

    public function testPeriodes(): void
    {
        self::assertSame('Avril – juin 2027', PeriodeTrimestre::contenant('2027-01-16')->suivant()->libelle());
        self::assertSame('Janvier – mars 2027', PeriodeTrimestre::contenant('2026-12-26')->suivant()->libelle());
        self::assertSame('PLANNING-2027-T3-JUILLET-AOUT-SEPTEMBRE', (new PeriodeTrimestre(2027, 3))->nomDeFichier());
        self::assertSame('PLANNING OCTOBRE NOVEMBRE DÉCEMBRE 2026', (new PeriodeTrimestre(2026, 4))->titreDansLeSheet());
        self::assertCount(13, (new PeriodeTrimestre(2027, 2))->samedis());
        // Le 1er juillet 2028 est un samedi : 14 samedis.
        self::assertCount(14, (new PeriodeTrimestre(2028, 3))->samedis());
        self::assertSame('2028-07-01', (new PeriodeTrimestre(2028, 3))->samedis()[0]);
    }

    public function testUnTrimestreEstProcheDeuxMoisAvant(): void
    {
        $avril = new PeriodeTrimestre(2027, 2);

        self::assertFalse($avril->estProche(new \DateTimeImmutable('2027-01-31')));
        self::assertTrue($avril->estProche(new \DateTimeImmutable('2027-02-01')));
        self::assertTrue($avril->estProche(new \DateTimeImmutable('2027-05-01')));
    }

    public function testGenereLeSheetDuTrimestreSuivant(): void
    {
        $nouveau = $this->generateur->generer($this->source);

        self::assertSame('Avril – juin 2027', $nouveau->getLabel());
        self::assertSame('PLANNING-2027-T2-AVRIL-MAI-JUIN', $this->sheets->noms[$nouveau->getSpreadsheetId()]);
        self::assertCount(13, $nouveau->getSaturdays());
        self::assertSame('2027-04-03', $nouveau->getSaturdays()[0]);
        self::assertSame('2027-06-26', $nouveau->getSaturdays()[12]);

        $valeurs = $this->sheets->lire($nouveau->getSpreadsheetId());
        // Titre, responsables et libellés gardés.
        self::assertSame('PLANNING AVRIL MAI JUIN 2027', $valeurs[1][1]);
        self::assertSame('RESP', $valeurs[8][0]);
        self::assertSame('SONORISATION', $valeurs[8][1]);
        // Grille vidée, y compris sous le culte.
        self::assertSame('', $valeurs[8][2]);
        self::assertSame('', $valeurs[4][2]);
        self::assertSame('', $valeurs[14][2]);
        // Dimanches et mercredis recalés sur les nouveaux samedis ; la date isolée effacée.
        self::assertSame(FauxSheets::serie('2027-04-04'), $valeurs[13][2]);
        self::assertSame(FauxSheets::serie('2027-04-07'), $valeurs[15][2]);
        self::assertSame(FauxSheets::serie('2027-06-30'), $valeurs[15][14]);
        self::assertSame('', $valeurs[16][3]);
        // La grille fusionnée est défaite, pas le titre.
        $defaites = array_column(array_column($this->sheets->requetes, 'unmergeCells'), 'range');
        self::assertCount(1, $defaites);
        self::assertSame(8, $defaites[0]['startRowIndex']);
        // Rien d'importé : la grille est vide.
        self::assertSame(0, $this->em->getRepository(\App\Entity\Assignment::class)->count(['quarter' => $nouveau]));
    }

    public function testAjouteUneColonneQuandIlYAUnSamediDePlus(): void
    {
        $source = new \App\Entity\Quarter('T2 2028', 'sheet-de-test-2028-0000000');
        $grille = FauxSheets::planning();
        // Trois samedis d'avril 2028 à la place de ceux de janvier 2027.
        $grille[3][2] = FauxSheets::serie('2028-04-01');
        $grille[3][3] = FauxSheets::serie('2028-04-08');
        $grille[3][4] = FauxSheets::serie('2028-04-15');
        $this->sheets->fichiers[$source->getSpreadsheetId()] = $grille;
        $this->em->persist($source);
        $this->em->flush();
        static::getContainer()->get(Synchroniseur::class)->tirer($source);

        $nouveau = $this->generateur->generer($source);

        self::assertSame('Juillet – septembre 2028', $nouveau->getLabel());
        self::assertCount(14, $nouveau->getSaturdays());
        $valeurs = $this->sheets->lire($nouveau->getSpreadsheetId());
        self::assertSame(FauxSheets::serie('2028-09-30'), $valeurs[3][15]);
        self::assertSame('SONORISATION', $valeurs[8][1]);
    }

    public function testProchainePeriodeSauteLesTrimestresDejaRelies(): void
    {
        // Le premier trimestre 2027 est déjà relié.
        self::assertSame('2027-T2', $this->generateur->prochainePeriode(new \DateTimeImmutable('2026-12-24'))->code());
        self::assertSame('2026-T4', $this->generateur->prochainePeriode(new \DateTimeImmutable('2026-09-30'))->code());
    }

    public function testCreeUnSheetViergeQuiServiraDeModele(): void
    {
        // 14 samedis.
        $nouveau = $this->generateur->genererVierge(new PeriodeTrimestre(2028, 3));

        $id = $nouveau->getSpreadsheetId();
        self::assertSame('PLANNING-2028-T3-JUILLET-AOUT-SEPTEMBRE', $this->sheets->noms[$id]);
        self::assertSame((new PeriodeTrimestre(2028, 3))->samedis(), $nouveau->getSaturdays());
        self::assertSame('PLANNING JUILLET AOÛT SEPTEMBRE 2028', $this->sheets->lire($id)[1][1]);
        self::assertSame(0, $this->em->getRepository(\App\Entity\Assignment::class)->count(['quarter' => $nouveau]));
        // La grille habituelle, avec les dates de la semaine.
        $valeurs = $this->sheets->lire($id);
        self::assertSame('ENTRETIEN', $valeurs[4][1]);
        self::assertSame("SABBAT\nAPRÈS-MIDI", $valeurs[20][1]);
        self::assertSame(FauxSheets::serie('2028-07-02'), $valeurs[22][2]);
        self::assertSame(FauxSheets::serie('2028-07-05'), $valeurs[24][2]);
        // Les deux lignes de postes sont reconnues.
        self::assertSame(0, $this->em->getRepository(\App\Entity\Alert::class)->count(['quarter' => $nouveau]));

        $suivant = $this->generateur->generer($nouveau);
        self::assertSame('Octobre – décembre 2028', $suivant->getLabel());
        self::assertSame(0, $this->em->getRepository(\App\Entity\Alert::class)->count(['quarter' => $suivant]));
        $valeurs = $this->sheets->lire($suivant->getSpreadsheetId());
        self::assertSame(FauxSheets::serie('2028-10-08'), $valeurs[22][2]);
        self::assertSame('Version', $valeurs[27][6]);
    }

    public function testPreparerGardeLeBasDePage(): void
    {
        $grille = FauxSheets::planning();
        $grille[] = [];
        $grille[] = [null, 'RÉUNION', 'code inventé'];
        $this->sheets->fichiers[self::ID] = $grille;
        $this->sheets->fusions[self::ID][] = ['startRowIndex' => 18, 'endRowIndex' => 19, 'startColumnIndex' => 3, 'endColumnIndex' => 5];

        $valeurs = $this->sheets->lire($this->generateur->generer($this->source)->getSpreadsheetId());

        self::assertSame('code inventé', $valeurs[18][2]);
        self::assertSame('', $valeurs[14][2]);
        self::assertCount(1, array_filter(array_column($this->sheets->requetes, 'unmergeCells')));
    }

    public function testRefuseUnSheetViergePourUnTrimestreDejaRelie(): void
    {
        $this->expectExceptionMessage('existe déjà');
        $this->generateur->genererVierge(new PeriodeTrimestre(2027, 1));
    }

    public function testRefuseDeGenererDeuxFois(): void
    {
        $this->generateur->generer($this->source);

        $this->expectExceptionMessage('existe déjà');
        $this->generateur->generer($this->em->find(\App\Entity\Quarter::class, $this->source->getId()));
    }
}
