<?php

namespace App\Tests\Planning;

use App\Planning\Grille\Texte;
use PHPUnit\Framework\TestCase;

final class TexteTest extends TestCase
{
    public function testInitialesDifferentes(): void
    {
        self::assertTrue(Texte::initialesDifferentes('PASCAL P.', 'Pascal G'));
        self::assertFalse(Texte::initialesDifferentes('PASCAL P.', 'PASCAL P'));
        self::assertFalse(Texte::initialesDifferentes('GASPAR', 'GASPARD'));
    }

    public function testRetourALaLigneEtBarre(): void
    {
        self::assertSame(['A', 'B', 'C'], Texte::decouper("A\nB / C", 3));
    }

    public function testEspaceQuandIlManqueDesNoms(): void
    {
        self::assertSame(['BASILE P.', 'NINA', 'OSCAR'], Texte::decouper('BASILE P. NINA OSCAR', 3));
    }

    public function testNomComposeSeulSurUnePlace(): void
    {
        self::assertSame(['LOUIS ARTHUR'], Texte::decouper('LOUIS ARTHUR', 1));
    }

    public function testAssezDeNomsOnNeCoupePasLesEspaces(): void
    {
        self::assertSame(['NINA', 'BASILE R.'], Texte::decouper("NINA\nBASILE R.", 2));
    }

    public function testNormalisation(): void
    {
        self::assertSame('FÉLIX', Texte::nom('  Félix '));
        self::assertSame('PRESIDENCE CATECHESE', Texte::libelle("PRÉSIDENCE\nCATÉCHÈSE"));
        self::assertSame('DIAPORAMAS PROD VIDEO', Texte::libelle("DIAPORAMAS\nPROD. VIDÉO"));
        self::assertFalse(Texte::estUnePersonne('Pasteur'));
        self::assertTrue(Texte::estUnePersonne('Iris'));
        self::assertTrue(Texte::estUnePersonne('Pascal P.'));
        self::assertFalse(Texte::estUnePersonne("#VALUE! (Function YEAR parameter 1 expects number values. But 'IRIS' is a text)"));
        self::assertFalse(Texte::estUnePersonne('#REF!'));
        self::assertFalse(Texte::estUnePersonne('15H'));
        self::assertFalse(Texte::estUnePersonne('14H30 + 15H30'));
        self::assertFalse(Texte::estUnePersonne('MARDI 2'));
    }

    public function testUneNoteNestPasUnNom(): void
    {
        foreach (['Baptême', 'SAINTE CÈNE', 'Explorateurs', 'Aînés', 'Semaine', 'de prière J.A.', "DE L'UNION", 'à', '? GYD ?', '(Plessé)', '15H', 'Réunion : salle 2'] as $note) {
            self::assertTrue(Texte::ressembleAUneNote($note), $note);
        }
        foreach (['Iris', 'Pascal P.', 'Pascal A', 'Léa D.', 'Jean-Marc', 'Noah (Plessé)'] as $nom) {
            self::assertFalse(Texte::ressembleAUneNote($nom), $nom);
        }
    }

    public function testUnComplementEntreParenthesesResteAvecLeNom(): void
    {
        self::assertSame(['Noah (Plessé)'], Texte::parPlace("Noah\n(Plessé)", 1));
        self::assertSame(['IRIS', 'Noah (Plessé)'], Texte::parPlace("IRIS\nNoah\n(Plessé)", 2));
        self::assertSame(Texte::cle('Noah'), Texte::cle('NOAH (Plessé)'));
        self::assertSame('Assemblée régionale à Rennes', Texte::note("Assemblée\n régionale\nà   Rennes "));
    }
}
