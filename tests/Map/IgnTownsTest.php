<?php

namespace App\Tests\Map;

use App\Map\IgnTowns;
use App\Support\Values;
use App\Tests\Support\Given;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** IGN answers taken from real answers (December 2026), reduced. */
final class IgnTownsTest extends TestCase
{
    /**
     * @param array<array-key, list<array<string, string>>> $replies  request (q, and citycode or postcode) => properties of the places
     * @param array<mixed>                                  $requests
     */
    private static function ign(array $replies, ?array &$requests = []): IgnTowns
    {
        return new IgnTowns(new MockHttpClient(function (string $method, string $url) use ($replies, &$requests) {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $q);
            $requests[] = $q;
            $key = Values::string($q, 'q').(isset($q['citycode']) ? '@'.Values::string($q, 'citycode') : '').(isset($q['postcode']) ? '#'.Values::string($q, 'postcode') : '');

            return new MockResponse(json_encode(['features' => array_map(fn ($p) => ['properties' => $p], $replies[$key] ?? [])], \JSON_THROW_ON_ERROR));
        }));
    }

    public function testATownsPostcodesAreReadOnItsStreets(): void
    {
        $nantes = ['name' => 'Nantes', 'postcode' => '44000', 'citycode' => '44109'];
        $ign = self::ign([
            'Nantes' => [$nantes, ['name' => 'Nantes-en-Ratier', 'postcode' => '38350', 'citycode' => '38273']],
            'rue@44109' => [['postcode' => '44100'], ['postcode' => '44000'], ['postcode' => '44300']],
            'avenue@44109' => [['postcode' => '44200']],
        ], $requests);
        self::assertSame([['town' => 'Nantes', 'postcodes' => ['44000', '44100', '44200', '44300']]], $ign->byName('Nantes'));
        self::assertSame(['q' => 'Nantes', 'type' => 'municipality', 'limit' => '20', 'index' => 'address'], Given::first(Given::array($requests)));
    }

    public function testSameNamedTownsStayDistinct(): void
    {
        $ign = self::ign(['Saint-Denis' => [
            ['name' => 'Saint-Denis', 'postcode' => '97400', 'citycode' => '97411'],
            ['name' => 'Saint-Denis', 'postcode' => '93200', 'citycode' => '93066'],
            ['name' => 'Saint-Denis-en-Val', 'postcode' => '45560', 'citycode' => '45274'],
        ]]);
        self::assertCount(2, $ign->byName('Saint-Denis'));
        self::assertSame([], self::ign([])->byName('Nulle-part'));
    }

    public function testTheTownsOfAPostcode(): void
    {
        $ign = self::ign([
            '44470' => [['name' => 'Carquefou', 'postcode' => '44470'], ['name' => 'Mauves-sur-Loire', 'postcode' => '44470']],
            'rue#44470' => [['city' => 'Carquefou'], ['city' => 'Thouaré-sur-Loire']],
            '75011' => [['name' => 'Paris 11e Arrondissement', 'postcode' => '75011']],
            'rue#75011' => [['city' => 'Paris']],
        ]);
        self::assertSame(['Carquefou', 'Mauves-sur-Loire', 'Thouaré-sur-Loire'], $ign->byPostcode('44470'));
        self::assertSame(['Paris'], $ign->byPostcode('75011'));
        self::assertSame([], $ign->byPostcode('SW1A 1AA'));
    }

    public function testATownsSpellingsAreEquivalent(): void
    {
        self::assertSame(IgnTowns::key('Saint-Herblain'), IgnTowns::key('st herblain'));
        self::assertSame(IgnTowns::key('Thouaré-sur-Loire'), IgnTowns::key('THOUARE SUR LOIRE'));
    }

    public function testAServiceOutage(): void
    {
        $this->expectException(\RuntimeException::class);
        (new IgnTowns(new MockHttpClient(new MockResponse('', ['http_code' => 503]))))->byName('Nantes');
    }
}
