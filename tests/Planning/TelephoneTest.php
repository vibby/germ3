<?php

namespace App\Tests\Planning;

use App\Planning\Telephone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Numéros des tranches réservées à la fiction. */
final class TelephoneTest extends TestCase
{
    #[DataProvider('saisies')]
    public function testNormaliser(string $saisie, ?string $attendu): void
    {
        self::assertSame($attendu, Telephone::normaliser($saisie));
    }

    /** @return iterable<array{string, ?string}> */
    public static function saisies(): iterable
    {
        yield ['06 39 98 00 01', '+33639980001'];
        yield ['06.39.98.00.01', '+33639980001'];
        yield ['+33 6 39 98 00 01', '+33639980001'];
        yield ['+33 (0)6 39 98 00 01', '+33639980001'];
        yield ['+33 06 39 98 00 01', '+33639980001'];
        yield ['0033639980001', '+33639980001'];
        yield ['+44 7700 900123', '+447700900123'];
        yield ['06 39 98 00', null];
        yield ['+33 6 39', null];
        yield ['639980001', null];
        yield ['06 39 98 00 01 ou 02', null];
        yield ['', null];
    }

    public function testLisible(): void
    {
        self::assertSame('06 39 98 00 01', Telephone::lisible('+33639980001'));
        self::assertSame('+447700900123', Telephone::lisible('+447700900123'));
    }
}
