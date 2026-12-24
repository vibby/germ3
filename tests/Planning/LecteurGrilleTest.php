<?php

namespace App\Tests\Planning;

use App\Planning\Grille\GrilleLue;
use App\Planning\Grille\LecteurGrille;
use App\Tests\Support\FauxSheets;
use App\Tests\Support\RolesDeDepart;
use PHPUnit\Framework\TestCase;

final class LecteurGrilleTest extends TestCase
{
    public function testLitLesSamedisEtLesRolesDeLaV1(): void
    {
        $grille = (new LecteurGrille())->lire(FauxSheets::planning(), RolesDeDepart::tous());

        self::assertSame(['2027-01-02', '2027-01-09', '2027-01-16'], $grille->samedis());
        self::assertSame("IRIS\nJULES", $grille->texte(RolesDeDepart::sono(), '2027-01-02'));
        self::assertSame('HUGO', $grille->texte(RolesDeDepart::diaporama(), '2027-01-09'));
        self::assertSame('C9', $grille->a1(RolesDeDepart::sono(), '2027-01-02'));
        self::assertSame('E8', $grille->a1(RolesDeDepart::diaporama(), '2027-01-16'));
    }

    public function testSArreteAuSamediApresMidi(): void
    {
        $grille = (new LecteurGrille())->lire(FauxSheets::planning(), RolesDeDepart::tous());

        self::assertSame(8, $grille->lignes['sonorisation']);
    }

    public function testProgrammesParticuliers(): void
    {
        $grille = (new LecteurGrille())->lire(FauxSheets::planning(), RolesDeDepart::tous());

        self::assertSame(['2027-01-09' => ['retraite'], '2027-01-16' => ['sainte_cene']], $grille->programmes);
    }

    public function testUneLigneInsereeNeCassePasLeReperage(): void
    {
        $valeurs = FauxSheets::planning();
        array_splice($valeurs, 5, 0, [['', 'NOUVELLE LIGNE', 'X']]);
        $grille = (new LecteurGrille())->lire($valeurs, RolesDeDepart::tous());

        self::assertSame('C10', $grille->a1(RolesDeDepart::sono(), '2027-01-02'));
        self::assertSame("IRIS\nJULES", $grille->texte(RolesDeDepart::sono(), '2027-01-02'));
    }

    public function testLettresDeColonne(): void
    {
        self::assertSame('A', GrilleLue::lettres(0));
        self::assertSame('Z', GrilleLue::lettres(25));
        self::assertSame('AA', GrilleLue::lettres(26));
        self::assertSame('AZ', GrilleLue::lettres(51));
    }

    public function testSansDatesErreurClaire(): void
    {
        $this->expectExceptionMessage('Aucune ligne de dates');
        (new LecteurGrille())->lire([['a', 'b']], RolesDeDepart::tous());
    }
}
