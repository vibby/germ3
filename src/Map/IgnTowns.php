<?php

namespace App\Map;

use App\Language\Failure;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\String\u;

/**
 * Les communes et leurs codes postaux, par le service de géocodage de l'IGN
 * (Base Adresse Nationale). La fiche d'une commune n'y porte qu'un code postal
 * (44000 pour Nantes, qui en a quatre) : les autres se lisent sur ses voies,
 * cherchées par code commune, ce qui couvre aussi les arrondissements de
 * Paris, Lyon et Marseille. Seul le nom de la commune ou le code postal part.
 */
final class IgnTowns implements Towns
{
    private const URL = 'https://data.geopf.fr/geocodage/search';

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public function byName(string $town): array
    {
        $searched = self::key($town);
        if ('' === $searched) {
            return [];
        }
        $matches = [];
        foreach ($this->search(['q' => mb_substr($town, 0, 100), 'type' => 'municipality', 'limit' => 20]) as $venue) {
            if (self::key($venue['name'] ?? '') === $searched && isset($venue['citycode'])) {
                $matches[$venue['citycode']] ??= ['commune' => (string) $venue['name'], 'codes_postaux' => []];
                $matches[$venue['citycode']]['codes_postaux'][] = (string) ($venue['postcode'] ?? '');
            }
        }
        // Une seule commune de ce nom : ses voies donnent ses autres codes postaux.
        if (1 === \count($matches)) {
            $code = array_key_first($matches);
            foreach (['rue', 'avenue', 'chemin'] as $lane) {
                foreach ($this->search(['q' => $lane, 'citycode' => $code, 'limit' => 50]) as $venue) {
                    $matches[$code]['codes_postaux'][] = (string) ($venue['postcode'] ?? '');
                }
            }
        }

        return array_values(array_map(function (array $c) {
            $codes = array_values(array_unique(array_filter($c['codes_postaux'])));
            sort($codes);

            return ['commune' => $c['commune'], 'codes_postaux' => $codes];
        }, $matches));
    }

    public function byPostcode(string $postcode): array
    {
        if (!preg_match('/^\d{5}$/', $postcode)) {
            return [];
        }
        $names = [];
        foreach ($this->search(['q' => $postcode, 'type' => 'municipality', 'limit' => 20]) as $venue) {
            // Les arrondissements (« Paris 11e Arrondissement ») se rangent sous leur commune, lue sur les voies.
            if (($venue['postcode'] ?? null) === $postcode && !preg_match('/\d+(er|e) Arrondissement$/u', $venue['name'] ?? '')) {
                $names[] = (string) $venue['name'];
            }
        }
        foreach ($this->search(['q' => 'rue', 'postcode' => $postcode, 'limit' => 50]) as $venue) {
            $names[] = (string) ($venue['city'] ?? '');
        }

        return array_values(array_unique(array_filter($names)));
    }

    /** @return list<array<string, mixed>> les propriétés des lieux trouvés */
    private function search(array $query): array
    {
        try {
            $response = $this->http->request('GET', self::URL, ['query' => $query + ['index' => 'address'], 'timeout' => 8])->toArray();
        } catch (\Throwable $e) {
            throw Failure::translatable('The geocoding service does not respond: %erreur%', ['%erreur%' => $e->getMessage()], $e);
        }

        return array_values(array_filter(array_map(fn ($f) => $f['properties'] ?? null, $response['features'] ?? []), 'is_array'));
    }

    /** « St-Herblain », « saint herblain » et « Saint-Herblain » se valent. */
    public static function key(string $name): string
    {
        $key = trim((string) preg_replace('/[^a-z0-9]+/', ' ', u($name)->ascii()->lower()->toString()));

        return (string) preg_replace(['/^st /', '/^ste /', '/ st /', '/ ste /'], ['saint ', 'sainte ', ' saint ', ' sainte '], $key);
    }
}
