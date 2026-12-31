<?php

namespace App\Carte;

use App\Langue\Echec;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Le service de géocodage de l'IGN (Géoplateforme), qui reprend la Base
 * Adresse Nationale : gratuit, sans clé, pour les adresses en France.
 * Seule l'adresse lui est envoyée, jamais le nom de la personne.
 */
final class GeocodeurIgn implements Geocodeur
{
    private const ADRESSE = 'https://data.geopf.fr/geocodage/search';
    /** En dessous, la réponse ressemble trop peu à l'adresse saisie. */
    private const SCORE_MIN = 0.5;

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public function trouver(string $adresse): ?array
    {
        $adresse = trim((string) preg_replace('/\s+/u', ' ', $adresse));
        if ('' === $adresse) {
            return null;
        }
        try {
            $reponse = $this->http->request('GET', self::ADRESSE, [
                'query' => ['q' => mb_substr($adresse, 0, 200), 'limit' => 1, 'index' => 'address'],
                'timeout' => 8,
            ])->toArray();
        } catch (\Throwable $e) {
            throw Echec::traduisible('Le service de géocodage ne répond pas : %erreur%', ['%erreur%' => $e->getMessage()], $e);
        }
        $lieu = $reponse['features'][0] ?? null;
        [$longitude, $latitude] = $lieu['geometry']['coordinates'] ?? [null, null];
        if (!is_numeric($latitude) || !is_numeric($longitude) || (float) ($lieu['properties']['score'] ?? 0) < self::SCORE_MIN) {
            return null;
        }

        return ['latitude' => (float) $latitude, 'longitude' => (float) $longitude, 'libelle' => (string) ($lieu['properties']['label'] ?? $adresse)];
    }
}
