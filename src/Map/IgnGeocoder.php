<?php

namespace App\Map;

use App\Language\Failure;
use App\Support\Values;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * IGN's geocoding service (Géoplateforme), based on the Base Adresse
 * Nationale: free, without a key, for addresses in France.
 * Only the address is sent to it, never the person's name.
 */
final class IgnGeocoder implements Geocoder
{
    private const URL = 'https://data.geopf.fr/geocodage/search';
    /** Below this, the answer looks too little like the address entered. */
    private const MIN_SCORE = 0.5;

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public function find(string $address): ?array
    {
        $address = trim((string) preg_replace('/\s+/u', ' ', $address));
        if ('' === $address) {
            return null;
        }
        try {
            $response = $this->http->request('GET', self::URL, [
                'query' => ['q' => mb_substr($address, 0, 200), 'limit' => 1, 'index' => 'address'],
                'timeout' => 8,
            ])->toArray();
        } catch (\Throwable $e) {
            throw Failure::translatable('The geocoding service does not respond: %error%', ['%error%' => $e->getMessage()], $e);
        }
        $venue = Values::at($response, 'features', 0);
        $longitude = Values::float($venue, 'geometry', 'coordinates', 0);
        $latitude = Values::float($venue, 'geometry', 'coordinates', 1);
        if (null === $latitude || null === $longitude || (Values::float($venue, 'properties', 'score') ?? 0) < self::MIN_SCORE) {
            return null;
        }

        return ['latitude' => $latitude, 'longitude' => $longitude, 'label' => Values::nullableString($venue, 'properties', 'label') ?? $address];
    }
}
