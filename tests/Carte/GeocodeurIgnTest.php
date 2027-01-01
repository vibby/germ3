<?php

namespace App\Tests\Carte;

use App\Map\IgnGeocoder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GeocodeurIgnTest extends TestCase
{
    private static function response(float $score): MockResponse
    {
        return new MockResponse(json_encode(['type' => 'FeatureCollection', 'features' => [[
            'type' => 'Feature',
            'geometry' => ['type' => 'Point', 'coordinates' => [-1.559, 47.214]],
            'properties' => ['label' => '2 Place Royale 44000 Nantes', 'score' => $score],
        ]]]));
    }

    public function testTrouveLesCoordonnees(): void
    {
        $request = null;
        $http = new MockHttpClient(function (string $method, string $url) use (&$request) {
            $request = $url;

            return self::response(0.93);
        });
        $found = (new IgnGeocoder($http))->find("2 place Royale\n44000   Nantes");

        self::assertSame(['latitude' => 47.214, 'longitude' => -1.559, 'libelle' => '2 Place Royale 44000 Nantes'], $found);
        self::assertStringStartsWith('https://data.geopf.fr/geocodage/search?', $request);
        parse_str((string) parse_url($request, \PHP_URL_QUERY), $query);
        self::assertSame(['q' => '2 place Royale 44000 Nantes', 'limit' => '1', 'index' => 'address'], $query);
    }

    public function testUneReponseTropIncertaineNeComptePas(): void
    {
        self::assertNull((new IgnGeocoder(new MockHttpClient(self::response(0.3))))->find('quelque part'));
        self::assertNull((new IgnGeocoder(new MockHttpClient(new MockResponse('{"features":[]}'))))->find('nulle part'));
        self::assertNull((new IgnGeocoder(new MockHttpClient([])))->find('   '));
    }

    public function testUnServiceEnPanne(): void
    {
        $this->expectException(\RuntimeException::class);
        (new IgnGeocoder(new MockHttpClient(new MockResponse('', ['http_code' => 503]))))->find('2 place Royale 44000 Nantes');
    }
}
