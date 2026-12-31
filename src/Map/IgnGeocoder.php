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

    public function find(string $adresse): ?array
    {
        $adresse = trim((string) preg_replace('/\s+/u', ' ', $adresse));
        if ('' === $adresse) {
            return null;
        }
        try {
            $reponse = $this->http->request('GET', self::URL, [
                'query' => ['q' => mb_substr($adresse, 0, 200), 'limit' => 1, 'index' => 'address'],
                'timeout' => 8,
            ])->toArray();
        } catch (\Throwable $e) {
            throw Failure::translatable('The geocoding service does not respond: %erreur%', ['%erreur%' => $e->getMessage()], $e);
        }
        $lieu = $reponse['features'][0] ?? null;
        [$longitude, $latitude] = $lieu['geometry']['coordinates'] ?? [null, null];
        if (!is_numeric($latitude) || !is_numeric($longitude) || (float) ($lieu['properties']['score'] ?? 0) < self::MIN_SCORE) {
            return null;
        }

        return ['latitude' => (float) $latitude, 'longitude' => (float) $longitude, 'libelle' => (string) ($lieu['properties']['label'] ?? $adresse)];
    }
}
