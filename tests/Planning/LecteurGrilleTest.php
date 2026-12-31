<?php

namespace App\Tests\Planning;

use App\Entity\Event;
use App\Entity\Venue;
use App\Entity\Duty;
use App\Planning\Grille\GrilleLue;
use App\Planning\Grille\LecteurGrille;
use App\Tests\Support\FauxSheets;
use App\Tests\Support\PostesDeDepart;
use PHPUnit\Framework\TestCase;

final class LecteurGrilleTest extends TestCase
{
    public function testLitLesSamedisEtLesPostesDeLaV1(): void
    {
        $grille = (new LecteurGrille())->lire(FauxSheets::planning(), PostesDeDepart::postes());

        self::assertSame(['2027-01-02', '2027-01-09', '2027-01-16'], $grille->samedis());
        self::assertSame("IRIS\nJULES", $grille->texte(PostesDeDepart::sono(), '2027-01-02'));
        self::assertSame('HUGO', $grille->texte(PostesDeDepart::diaporama(), '2027-01-09'));
        self::assertSame('C9', $grille->a1(PostesDeDepart::sono(), '2027-01-02'));
        self::assertSame('E8', $grille->a1(PostesDeDepart::diaporama(), '2027-01-16'));
    }

    public function testSArreteAuSamediApresMidi(): void
    {
        $grille = (new LecteurGrille())->lire(FauxSheets::planning(), PostesDeDepart::postes());

        self::assertSame(8, $grille->lignes['sonorisation']);
    }

    public function testChaqueEvenementLitSaSectionDuSheet(): void
    {
        $nantes = new \App\Entity\Venue('Nantes', 1, true);
        $culte = new \App\Entity\Event('Culte du samedi matin', $nantes);
        $apresMidi = new \App\Entity\Event('Samedi après-midi', $nantes, 0, null, 2, 'SABBAT APRÈS-MIDI');
        $dimanche = new \App\Entity\Event('Dimanche', $nantes, 1, null, 3, 'EN SEMAINE');
        $mercredi = new \App\Entity\Event('Mercredi soir', $nantes, 4, '19:30', 4, 'MERCREDI*');
        $postes = [
            new \App\Entity\Duty($culte, 'sonorisation', 'Sonorisation', 'SONORISATION'),
            $sonoApresMidi = new \App\Entity\Duty($apresMidi, 'sono_apres_midi', 'Sonorisation', 'SONORISATION'),
            $repas = new \App\Entity\Duty($apresMidi, 'repas', 'Programme', 'SABBAT APRÈS-MIDI'),
            $semaine = new \App\Entity\Duty($dimanche, 'dimanche', 'Activité', 'EN SEMAINE'),
            new \App\Entity\Duty($mercredi, 'mercredi', 'Réunion', 'MERCREDI*'),
        ];

        $grille = (new LecteurGrille())->lire(FauxSheets::planning(), $postes);

        // La sonorisation du culte reste celle du haut ; celle de l'après-midi est dans sa section.
        self::assertSame(['sonorisation' => 8, 'repas' => 11, 'sono_apres_midi' => 12, 'dimanche' => 14, 'mercredi' => 16], $grille->lignes);
        self::assertSame('NE PAS LIRE', $grille->texte($sonoApresMidi, '2027-01-02'));
        self::assertSame('REPAS', $grille->texte($repas, '2027-01-02'));
        // Ligne « EN SEMAINE » : les dates du dimanche, et les noms dessous.
        self::assertSame('BAPTÊME', $grille->texte($semaine, '2027-01-02'));
        self::assertSame('C15', $grille->a1($semaine, '2027-01-02'));
        self::assertSame('2027-01-03', $semaine->dateForSaturday('2027-01-02'));
        self::assertSame('2027-01-02', $semaine->saturdayOf('2027-01-03'));
        // Les programmes ne sont lus que dans la section du culte.
        self::assertSame(['2027-01-09' => ['retraite'], '2027-01-16' => ['sainte_cene']], $grille->programmes);
    }

    public function testProgrammesParticuliers(): void
    {
        $grille = (new LecteurGrille())->lire(FauxSheets::planning(), PostesDeDepart::postes());

        self::assertSame(['2027-01-09' => ['retraite'], '2027-01-16' => ['sainte_cene']], $grille->programmes);
    }

    public function testUneLigneInsereeNeCassePasLeReperage(): void
    {
        $valeurs = FauxSheets::planning();
        array_splice($valeurs, 5, 0, [['', 'NOUVELLE LIGNE', 'X']]);
        $grille = (new LecteurGrille())->lire($valeurs, PostesDeDepart::postes());

        self::assertSame('C10', $grille->a1(PostesDeDepart::sono(), '2027-01-02'));
        self::assertSame("IRIS\nJULES", $grille->texte(PostesDeDepart::sono(), '2027-01-02'));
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
        $this->expectExceptionMessage('No row of dates');
        (new LecteurGrille())->lire([['a', 'b']], PostesDeDepart::postes());
    }
}
