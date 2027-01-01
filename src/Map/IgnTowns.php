<?php

namespace App\Map;

use App\Language\Failure;
use App\Support\Values;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\String\u;

/**
 * Towns and their postcodes, from IGN's geocoding service (Base Adresse
 * Nationale). A town's entry carries only one postcode there (44000 for
 * Nantes, which has four): the others are read on its streets, searched by
 * town code, which also covers the arrondissements of Paris, Lyon and
 * Marseille. Only the town name or the postcode is sent.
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
            $cityCode = Values::nullableString($venue, 'citycode');
            if (self::key(Values::string($venue, 'name')) === $searched && null !== $cityCode) {
                $matches[$cityCode] ??= ['town' => Values::string($venue, 'name'), 'postcodes' => []];
                $matches[$cityCode]['postcodes'][] = Values::string($venue, 'postcode');
            }
        }
        // A single town with this name: its streets give its other postcodes.
        if (1 === \count($matches)) {
            $code = array_key_first($matches);
            foreach (['rue', 'avenue', 'chemin'] as $lane) {
                foreach ($this->search(['q' => $lane, 'citycode' => $code, 'limit' => 50]) as $venue) {
                    $matches[$code]['postcodes'][] = Values::string($venue, 'postcode');
                }
            }
        }

        return array_values(array_map(function (array $c) {
            $codes = array_values(array_unique(array_filter($c['postcodes'])));
            sort($codes);

            return ['town' => $c['town'], 'postcodes' => $codes];
        }, $matches));
    }

    public function byPostcode(string $postcode): array
    {
        if (!preg_match('/^\d{5}$/', $postcode)) {
            return [];
        }
        $names = [];
        foreach ($this->search(['q' => $postcode, 'type' => 'municipality', 'limit' => 20]) as $venue) {
            // Arrondissements ("Paris 11e Arrondissement") go under their town, read on the streets.
            $name = Values::string($venue, 'name');
            if (Values::nullableString($venue, 'postcode') === $postcode && !preg_match('/\d+(er|e) Arrondissement$/u', $name)) {
                $names[] = $name;
            }
        }
        foreach ($this->search(['q' => 'rue', 'postcode' => $postcode, 'limit' => 50]) as $venue) {
            $names[] = Values::string($venue, 'city');
        }

        return array_values(array_unique(array_filter($names)));
    }

    /**
     * @param array<string, string|int> $query
     *
     * @return list<array<string, mixed>> the properties of the places found
     */
    private function search(array $query): array
    {
        try {
            $response = $this->http->request('GET', self::URL, ['query' => $query + ['index' => 'address'], 'timeout' => 8])->toArray();
        } catch (\Throwable $e) {
            throw Failure::translatable('The geocoding service does not respond: %error%', ['%error%' => $e->getMessage()], $e);
        }

        return array_values(array_filter(array_map(static fn (mixed $f) => Values::map($f, 'properties'), Values::list($response, 'features'))));
    }

    /** "St-Herblain", "saint herblain" and "Saint-Herblain" are equivalent. */
    public static function key(string $name): string
    {
        $key = trim((string) preg_replace('/[^a-z0-9]+/', ' ', u($name)->ascii()->lower()->toString()));

        return (string) preg_replace(['/^st /', '/^ste /', '/ st /', '/ ste /'], ['saint ', 'sainte ', ' saint ', ' sainte '], $key);
    }
}
