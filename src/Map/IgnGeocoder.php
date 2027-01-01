<?php

namespace App\Map;

use App\Language\Failure;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Le service de géocodage de l'IGN (Géoplateforme), qui reprend la Base
 * Adresse Nationale : gratuit, sans clé, pour les adresses en France.
 * Seule l'adresse lui est envoyée, jamais le nom de la personne.
 */
final class IgnGeocoder implements Geocoder
{
    private const URL = 'https://data.geopf.fr/geocodage/search';
    /** En dessous, la réponse ressemble trop peu à l'adresse saisie. */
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
            throw Failure::translatable('The geocoding service does not respond: %erreur%', ['%erreur%' => $e->getMessage()], $e);
        }
        $venue = $response['features'][0] ?? null;
        [$longitude, $latitude] = $venue['geometry']['coordinates'] ?? [null, null];
        if (!is_numeric($latitude) || !is_numeric($longitude) || (float) ($venue['properties']['score'] ?? 0) < self::MIN_SCORE) {
            return null;
        }

        return ['latitude' => (float) $latitude, 'longitude' => (float) $longitude, 'libelle' => (string) ($venue['properties']['label'] ?? $address)];
    }
}
