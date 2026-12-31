<?php

namespace App\Tests\Planning;

use App\Entity\Event;
use App\Entity\Venue;
use App\Entity\Duty;
use App\Planning\Grid\ReadGrid;
use App\Planning\Grid\GridReader;
use App\Tests\Support\FauxSheets;
use App\Tests\Support\PostesDeDepart;
use PHPUnit\Framework\TestCase;

final class LecteurGrilleTest extends TestCase
{
    public function testLitLesSamedisEtLesPostesDeLaV1(): void
    {
        $grille = (new GridReader())->read(FauxSheets::planning(), PostesDeDepart::postes());

        self::assertSame(['2027-01-02', '2027-01-09', '2027-01-16'], $grille->saturdays());
        self::assertSame("IRIS\nJULES", $grille->text(PostesDeDepart::sono(), '2027-01-02'));
        self::assertSame('HUGO', $grille->text(PostesDeDepart::diaporama(), '2027-01-09'));
        self::assertSame('C9', $grille->a1(PostesDeDepart::sono(), '2027-01-02'));
        self::assertSame('E8', $grille->a1(PostesDeDepart::diaporama(), '2027-01-16'));
    }

    public function testSArreteAuSamediApresMidi(): void
    {
        $grille = (new GridReader())->read(FauxSheets::planning(), PostesDeDepart::postes());

        self::assertSame(8, $grille->rows['sonorisation']);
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

        $grille = (new GridReader())->read(FauxSheets::planning(), $postes);

        // La sonorisation du culte reste celle du haut ; celle de l'après-midi est dans sa section.
        self::assertSame(['sonorisation' => 8, 'repas' => 11, 'sono_apres_midi' => 12, 'dimanche' => 14, 'mercredi' => 16], $grille->rows);
        self::assertSame('NE PAS LIRE', $grille->text($sonoApresMidi, '2027-01-02'));
        self::assertSame('REPAS', $grille->text($repas, '2027-01-02'));
        // Ligne « EN SEMAINE » : les dates du dimanche, et les noms dessous.
        self::assertSame('BAPTÊME', $grille->text($semaine, '2027-01-02'));
        self::assertSame('C15', $grille->a1($semaine, '2027-01-02'));
        self::assertSame('2027-01-03', $semaine->dateForSaturday('2027-01-02'));
        self::assertSame('2027-01-02', $semaine->saturdayOf('2027-01-03'));
        // Les programmes ne sont lus que dans la section du culte.
        self::assertSame(['2027-01-09' => ['retraite'], '2027-01-16' => ['sainte_cene']], $grille->programs);
    }

    public function testProgrammesParticuliers(): void
    {
        $grille = (new GridReader())->read(FauxSheets::planning(), PostesDeDepart::postes());

        self::assertSame(['2027-01-09' => ['retraite'], '2027-01-16' => ['sainte_cene']], $grille->programs);
    }

    public function testUneLigneInsereeNeCassePasLeReperage(): void
    {
        $valeurs = FauxSheets::planning();
        array_splice($valeurs, 5, 0, [['', 'NOUVELLE LIGNE', 'X']]);
        $grille = (new GridReader())->read($valeurs, PostesDeDepart::postes());

        self::assertSame('C10', $grille->a1(PostesDeDepart::sono(), '2027-01-02'));
        self::assertSame("IRIS\nJULES", $grille->text(PostesDeDepart::sono(), '2027-01-02'));
    }

    public function testLettresDeColonne(): void
    {
        self::assertSame('A', ReadGrid::letters(0));
        self::assertSame('Z', ReadGrid::letters(25));
        self::assertSame('AA', ReadGrid::letters(26));
        self::assertSame('AZ', ReadGrid::letters(51));
    }

    public function testSansDatesErreurClaire(): void
    {
        $this->expectExceptionMessage('No row of dates');
        (new GridReader())->read([['a', 'b']], PostesDeDepart::postes());
    }
}
