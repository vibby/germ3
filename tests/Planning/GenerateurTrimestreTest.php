<?php

namespace App\Tests\Planning;

use App\Entity\Affectation;
use App\Entity\Trimestre;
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
    private Trimestre $source;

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
        $this->source = new Trimestre('T1 2027', self::ID);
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

    public function testGenereLeSheetDuTrimestreSuivant(): void
    {
        $nouveau = $this->generateur->generer($this->source);

        self::assertSame('Avril – juin 2027', $nouveau->getLibelle());
        self::assertSame('PLANNING-2027-T2-AVRIL-MAI-JUIN', $this->sheets->noms[$nouveau->getSpreadsheetId()]);
        self::assertCount(13, $nouveau->getSamedis());
        self::assertSame('2027-04-03', $nouveau->getSamedis()[0]);
        self::assertSame('2027-06-26', $nouveau->getSamedis()[12]);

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
        self::assertSame(0, $this->em->getRepository(Affectation::class)->count(['trimestre' => $nouveau]));
    }

    public function testAjouteUneColonneQuandIlYAUnSamediDePlus(): void
    {
        $source = new Trimestre('T2 2028', 'sheet-de-test-2028-0000000');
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

        self::assertSame('Juillet – septembre 2028', $nouveau->getLibelle());
        self::assertCount(14, $nouveau->getSamedis());
        $valeurs = $this->sheets->lire($nouveau->getSpreadsheetId());
        self::assertSame(FauxSheets::serie('2028-09-30'), $valeurs[3][15]);
        self::assertSame('SONORISATION', $valeurs[8][1]);
    }

    public function testRefuseDeGenererDeuxFois(): void
    {
        $this->generateur->generer($this->source);

        $this->expectExceptionMessage('existe déjà');
        $this->generateur->generer($this->em->find(Trimestre::class, $this->source->getId()));
    }
}
