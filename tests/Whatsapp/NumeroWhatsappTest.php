<?php

namespace App\Tests\Whatsapp;

use App\Whatsapp\NumeroWhatsapp;
use PHPUnit\Framework\TestCase;

final class NumeroWhatsappTest extends TestCase
{
    public function testUnNomApprouveQuiNEstPasEncoreApplique(): void
    {
        // Ce que Meta répond après l'approbation d'un nouveau nom (décembre 2026).
        $numero = new NumeroWhatsapp('+1 555-000-0000', 'Nom de test', 'NON_EXISTS', 'APPROVED');
        self::assertFalse($numero->peutEnvoyer());
        self::assertTrue($numero->nomApprouveEnAttente());
        self::assertStringContainsString('Meta a approuvé le nom « Nom de test », mais ne l’a pas encore appliqué au numéro', $numero->resume()->enFrancais());
        self::assertStringNotContainsString('aucun nom encore approuvé', $numero->resume()->enFrancais());
    }

    public function testLesAutresCas(): void
    {
        self::assertStringContainsString('approuvé.', (new NumeroWhatsapp('+33 6', 'N', 'APPROVED'))->resume()->enFrancais());
        $enExamen = new NumeroWhatsapp('+33 6', 'N', 'NON_EXISTS', 'PENDING_REVIEW');
        self::assertFalse($enExamen->nomApprouveEnAttente());
        self::assertStringContainsString('Changement de nom demandé : en cours d’examen par Meta.', $enExamen->resume()->enFrancais());
        self::assertStringContainsString('code 131037', $enExamen->resume()->enFrancais());
    }
}
