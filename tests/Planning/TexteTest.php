<?php

namespace App\Tests\Planning;

use App\Planning\Grid\Text;
use PHPUnit\Framework\TestCase;

final class TexteTest extends TestCase
{
    public function testInitialesDifferentes(): void
    {
        self::assertTrue(Text::differentInitials('PASCAL P.', 'Pascal G'));
        self::assertFalse(Text::differentInitials('PASCAL P.', 'PASCAL P'));
        self::assertFalse(Text::differentInitials('GASPAR', 'GASPARD'));
    }

    public function testRetourALaLigneEtBarre(): void
    {
        self::assertSame(['A', 'B', 'C'], Text::split("A\nB / C", 3));
    }

    public function testEspaceQuandIlManqueDesNoms(): void
    {
        self::assertSame(['BASILE P.', 'NINA', 'OSCAR'], Text::split('BASILE P. NINA OSCAR', 3));
    }

    public function testNomComposeSeulSurUnePlace(): void
    {
        self::assertSame(['LOUIS ARTHUR'], Text::split('LOUIS ARTHUR', 1));
    }

    public function testAssezDeNomsOnNeCoupePasLesEspaces(): void
    {
        self::assertSame(['NINA', 'BASILE R.'], Text::split("NINA\nBASILE R.", 2));
    }

    public function testNormalisation(): void
    {
        self::assertSame('FÉLIX', Text::name('  Félix '));
        self::assertSame('PRESIDENCE CATECHESE', Text::label("PRÉSIDENCE\nCATÉCHÈSE"));
        self::assertSame('DIAPORAMAS PROD VIDEO', Text::label("DIAPORAMAS\nPROD. VIDÉO"));
        self::assertFalse(Text::isPerson('Pasteur'));
        self::assertTrue(Text::isPerson('Iris'));
        self::assertTrue(Text::isPerson('Pascal P.'));
        self::assertFalse(Text::isPerson("#VALUE! (Function YEAR parameter 1 expects number values. But 'IRIS' is a text)"));
        self::assertFalse(Text::isPerson('#REF!'));
        self::assertFalse(Text::isPerson('15H'));
        self::assertFalse(Text::isPerson('14H30 + 15H30'));
        self::assertFalse(Text::isPerson('MARDI 2'));
    }

    public function testUneNoteNestPasUnNom(): void
    {
        foreach (['Baptême', 'SAINTE CÈNE', 'Explorateurs', 'Aînés', 'Semaine', 'de prière J.A.', "DE L'UNION", 'à', '? GYD ?', '(Plessé)', '15H', 'Réunion : salle 2'] as $note) {
            self::assertTrue(Text::looksLikeNote($note), $note);
        }
        foreach (['Iris', 'Pascal P.', 'Pascal A', 'Léa D.', 'Jean-Marc', 'Noah (Plessé)'] as $name) {
            self::assertFalse(Text::looksLikeNote($name), $name);
        }
    }

    public function testUnComplementEntreParenthesesResteAvecLeNom(): void
    {
        self::assertSame(['Noah (Plessé)'], Text::bySlot("Noah\n(Plessé)", 1));
        self::assertSame(['IRIS', 'Noah (Plessé)'], Text::bySlot("IRIS\nNoah\n(Plessé)", 2));
        self::assertSame(Text::key('Noah'), Text::key('NOAH (Plessé)'));
        self::assertSame('Assemblée régionale à Rennes', Text::note("Assemblée\n régionale\nà   Rennes "));
    }
}
