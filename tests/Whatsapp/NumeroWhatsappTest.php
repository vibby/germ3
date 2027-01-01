<?php

namespace App\Tests\Whatsapp;

use App\Whatsapp\WhatsappNumber;
use PHPUnit\Framework\TestCase;

final class NumeroWhatsappTest extends TestCase
{
    public function testUnNomApprouveQuiNEstPasEncoreApplique(): void
    {
        // Ce que Meta répond après l'approbation d'un nouveau nom (décembre 2026).
        $number = new WhatsappNumber('+1 555-000-0000', 'Nom de test', 'NON_EXISTS', 'APPROVED');
        self::assertFalse($number->canSend());
        self::assertTrue($number->approvedNamePending());
        self::assertStringContainsString('Meta a approuvé le nom « Nom de test », mais ne l’a pas encore appliqué au numéro', $number->summary()->inFrench());
        self::assertStringNotContainsString('aucun nom encore approuvé', $number->summary()->inFrench());
    }

    public function testLesAutresCas(): void
    {
        self::assertStringContainsString('approuvé.', (new WhatsappNumber('+33 6', 'N', 'APPROVED'))->summary()->inFrench());
        $underReview = new WhatsappNumber('+33 6', 'N', 'NON_EXISTS', 'PENDING_REVIEW');
        self::assertFalse($underReview->approvedNamePending());
        self::assertStringContainsString('Changement de nom demandé : en cours d’examen par Meta.', $underReview->summary()->inFrench());
        self::assertStringContainsString('code 131037', $underReview->summary()->inFrench());
    }
}
