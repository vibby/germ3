<?php

namespace App\Tests\Support;

use App\Support\Values;
use PHPUnit\Framework\TestCase;

final class ValuesTest extends TestCase
{
    public function testFollowsAPathOfKeys(): void
    {
        $data = ['messages' => [['id' => 'wamid.1']], 'error' => ['code' => '131026']];

        self::assertSame('wamid.1', Values::string($data, 'messages', 0, 'id'));
        self::assertSame(131026, Values::nullableInt($data, 'error', 'code'));
        self::assertNull(Values::at($data, 'messages', 1, 'id'));
        self::assertNull(Values::at('not an array', 'id'));
    }

    public function testGivesTheTypeAskedOrADefault(): void
    {
        $data = ['n' => 12, 'text' => 'douze', 'list' => ['a', 3, ['x'], null], 'yes' => true, 'lat' => '47.2'];

        self::assertSame('12', Values::string($data, 'n'));
        self::assertSame(0, Values::int($data, 'text'));
        self::assertNull(Values::nullableString($data, 'list'));
        self::assertSame(['a', '3'], Values::strings($data, 'list'));
        self::assertSame([], Values::list($data, 'text'));
        self::assertTrue(Values::bool($data, 'yes'));
        self::assertFalse(Values::bool($data, 'n'));
        self::assertSame(47.2, Values::float($data, 'lat'));
        self::assertNull(Values::nullableInt(['x' => '1.5'], 'x'));
    }

    public function testMapKeepsStringKeysAndDecodeRefusesInvalidJson(): void
    {
        self::assertSame(['a' => 1], Values::map([0 => 'x', 'a' => 1]));
        self::assertSame([], Values::map('x'));
        self::assertSame(['a' => 1], Values::decode('{"a":1}'));
        self::assertNull(Values::decode('{a'));
    }
}
