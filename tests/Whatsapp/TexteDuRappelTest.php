<?php

namespace App\Tests\Whatsapp;

use App\Whatsapp\Rappels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TexteDuRappelTest extends TestCase
{
    public function testLeTexteDeDepartEstValable(): void
    {
        self::assertNull(Rappels::erreurDeTexte(Rappels::TEXTE));
    }

    #[DataProvider('textesRefuses')]
    public function testRefuse(string $texte, string $erreur): void
    {
        self::assertStringContainsString($erreur, (string) Rappels::erreurDeTexte($texte));
    }

    public static function textesRefuses(): iterable
    {
        yield 'vide' => [' ', 'Écrivez'];
        yield 'trop long' => ['Bonjour {{1}}, le {{2}} pour {{3}} '.str_repeat('é', 1024), '1024'];
        yield 'variable absente' => ['Bonjour {{1}}, le {{2}} merci', 'une fois chacun'];
        yield 'variable en double' => ['Bonjour {{1}} {{1}}, le {{2}} pour {{3}} merci', 'une fois chacun'];
        yield 'variable inconnue' => ['Bonjour {{1}}, le {{2}} pour {{3}} et {{4}} merci', 'accolades'];
        yield 'au début' => ['{{1}}, le {{2}} pour {{3}} merci', 'ni commencer ni finir'];
        yield 'à la fin' => ['Bonjour {{1}}, le {{2}} pour {{3}}.', 'ni commencer ni finir'];
        yield 'collées' => ['Bonjour {{1}} {{2}} pour {{3}} merci', 'Séparez'];
    }
}
