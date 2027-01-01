<?php

namespace App\Tests\Map;

use App\Map\IgnGeocoder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class IgnGeocoderTest extends TestCase
{
    private static function response(float $score): MockResponse
    {
        return new MockResponse(json_encode(['type' => 'FeatureCollection', 'features' => [[
            'type' => 'Feature',
            'geometry' => ['type' => 'Point', 'coordinates' => [-1.559, 47.214]],
            'properties' => ['label' => '2 Place Royale 44000 Nantes', 'score' => $score],
        ]]], \JSON_THROW_ON_ERROR));
    }

    public function testFindsTheCoordinates(): void
    {
        $request = null;
        $http = new MockHttpClient(function (string $method, string $url) use (&$request) {
            $request = $url;

            return self::response(0.93);
        });
        $found = (new IgnGeocoder($http))->find("2 place Royale\n44000   Nantes");

        self::assertSame(['latitude' => 47.214, 'longitude' => -1.559, 'label' => '2 Place Royale 44000 Nantes'], $found);
        self::assertStringStartsWith('https://data.geopf.fr/geocodage/search?', (string) $request);
        parse_str((string) parse_url((string) $request, \PHP_URL_QUERY), $query);
        self::assertSame(['q' => '2 place Royale 44000 Nantes', 'limit' => '1', 'index' => 'address'], $query);
    }

    public function testAnAnswerTooUncertainDoesNotCount(): void
    {
        self::assertNull((new IgnGeocoder(new MockHttpClient(self::response(0.3))))->find('quelque part'));
        self::assertNull((new IgnGeocoder(new MockHttpClient(new MockResponse('{"features":[]}'))))->find('nulle part'));
        self::assertNull((new IgnGeocoder(new MockHttpClient([])))->find('   '));
    }

    public function testAServiceOutage(): void
    {
        $this->expectException(\RuntimeException::class);
        (new IgnGeocoder(new MockHttpClient(new MockResponse('', ['http_code' => 503]))))->find('2 place Royale 44000 Nantes');
    }
}
