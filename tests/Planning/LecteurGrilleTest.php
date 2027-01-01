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
        $grid = (new GridReader())->read(FauxSheets::schedule(), PostesDeDepart::duties());

        self::assertSame(['2027-01-02', '2027-01-09', '2027-01-16'], $grid->saturdays());
        self::assertSame("IRIS\nJULES", $grid->text(PostesDeDepart::soundDuty(), '2027-01-02'));
        self::assertSame('HUGO', $grid->text(PostesDeDepart::slideshow(), '2027-01-09'));
        self::assertSame('C9', $grid->a1(PostesDeDepart::soundDuty(), '2027-01-02'));
        self::assertSame('E8', $grid->a1(PostesDeDepart::slideshow(), '2027-01-16'));
    }

    public function testSArreteAuSamediApresMidi(): void
    {
        $grid = (new GridReader())->read(FauxSheets::schedule(), PostesDeDepart::duties());

        self::assertSame(8, $grid->rows['sonorisation']);
    }

    public function testChaqueEvenementLitSaSectionDuSheet(): void
    {
        $nantes = new \App\Entity\Venue('Nantes', 1, true);
        $worship = new \App\Entity\Event('Culte du samedi matin', $nantes);
        $afternoon = new \App\Entity\Event('Samedi après-midi', $nantes, 0, null, 2, 'SABBAT APRÈS-MIDI');
        $sunday = new \App\Entity\Event('Dimanche', $nantes, 1, null, 3, 'EN SEMAINE');
        $wednesday = new \App\Entity\Event('Mercredi soir', $nantes, 4, '19:30', 4, 'MERCREDI*');
        $duties = [
            new \App\Entity\Duty($worship, 'sonorisation', 'Sonorisation', 'SONORISATION'),
            $afternoonSound = new \App\Entity\Duty($afternoon, 'sono_apres_midi', 'Sonorisation', 'SONORISATION'),
            $meal = new \App\Entity\Duty($afternoon, 'repas', 'Programme', 'SABBAT APRÈS-MIDI'),
            $week = new \App\Entity\Duty($sunday, 'dimanche', 'Activité', 'EN SEMAINE'),
            new \App\Entity\Duty($wednesday, 'mercredi', 'Réunion', 'MERCREDI*'),
        ];

        $grid = (new GridReader())->read(FauxSheets::schedule(), $duties);

        // La sonorisation du culte reste celle du haut ; celle de l'après-midi est dans sa section.
        self::assertSame(['sonorisation' => 8, 'repas' => 11, 'sono_apres_midi' => 12, 'dimanche' => 14, 'mercredi' => 16], $grid->rows);
        self::assertSame('NE PAS LIRE', $grid->text($afternoonSound, '2027-01-02'));
        self::assertSame('REPAS', $grid->text($meal, '2027-01-02'));
        // Ligne « EN SEMAINE » : les dates du dimanche, et les noms dessous.
        self::assertSame('BAPTÊME', $grid->text($week, '2027-01-02'));
        self::assertSame('C15', $grid->a1($week, '2027-01-02'));
        self::assertSame('2027-01-03', $week->dateForSaturday('2027-01-02'));
        self::assertSame('2027-01-02', $week->saturdayOf('2027-01-03'));
        // Les programmes ne sont lus que dans la section du culte.
        self::assertSame(['2027-01-09' => ['retraite'], '2027-01-16' => ['sainte_cene']], $grid->programs);
    }

    public function testProgrammesParticuliers(): void
    {
        $grid = (new GridReader())->read(FauxSheets::schedule(), PostesDeDepart::duties());

        self::assertSame(['2027-01-09' => ['retraite'], '2027-01-16' => ['sainte_cene']], $grid->programs);
    }

    public function testUneLigneInsereeNeCassePasLeReperage(): void
    {
        $values = FauxSheets::schedule();
        array_splice($values, 5, 0, [['', 'NOUVELLE LIGNE', 'X']]);
        $grid = (new GridReader())->read($values, PostesDeDepart::duties());

        self::assertSame('C10', $grid->a1(PostesDeDepart::soundDuty(), '2027-01-02'));
        self::assertSame("IRIS\nJULES", $grid->text(PostesDeDepart::soundDuty(), '2027-01-02'));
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
        (new GridReader())->read([['a', 'b']], PostesDeDepart::duties());
    }
}
