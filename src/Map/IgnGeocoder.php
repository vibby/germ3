<?php

namespace App\Map;

use App\Language\Failure;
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
        $venue = $response['features'][0] ?? null;
        [$longitude, $latitude] = $venue['geometry']['coordinates'] ?? [null, null];
        if (!is_numeric($latitude) || !is_numeric($longitude) || (float) ($venue['properties']['score'] ?? 0) < self::MIN_SCORE) {
            return null;
        }

        return ['latitude' => (float) $latitude, 'longitude' => (float) $longitude, 'label' => (string) ($venue['properties']['label'] ?? $address)];
    }
}
