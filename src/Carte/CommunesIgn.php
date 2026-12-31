<?php

namespace App\Carte;

use App\Langue\Echec;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\String\u;

/**
 * Les communes et leurs codes postaux, par le service de géocodage de l'IGN
 * (Base Adresse Nationale). La fiche d'une commune n'y porte qu'un code postal
 * (44000 pour Nantes, qui en a quatre) : les autres se lisent sur ses voies,
 * cherchées par code commune, ce qui couvre aussi les arrondissements de
 * Paris, Lyon et Marseille. Seul le nom de la commune ou le code postal part.
 */
final class CommunesIgn implements Communes
{
    private const ADRESSE = 'https://data.geopf.fr/geocodage/search';

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public function parNom(string $commune): array
    {
        $cherche = self::cle($commune);
        if ('' === $cherche) {
            return [];
        }
        $trouvees = [];
        foreach ($this->chercher(['q' => mb_substr($commune, 0, 100), 'type' => 'municipality', 'limit' => 20]) as $lieu) {
            if (self::cle($lieu['name'] ?? '') === $cherche && isset($lieu['citycode'])) {
                $trouvees[$lieu['citycode']] ??= ['commune' => (string) $lieu['name'], 'codes_postaux' => []];
                $trouvees[$lieu['citycode']]['codes_postaux'][] = (string) ($lieu['postcode'] ?? '');
            }
        }
        // Une seule commune de ce nom : ses voies donnent ses autres codes postaux.
        if (1 === \count($trouvees)) {
            $code = array_key_first($trouvees);
            foreach (['rue', 'avenue', 'chemin'] as $voie) {
                foreach ($this->chercher(['q' => $voie, 'citycode' => $code, 'limit' => 50]) as $lieu) {
                    $trouvees[$code]['codes_postaux'][] = (string) ($lieu['postcode'] ?? '');
                }
            }
        }

        return array_values(array_map(function (array $c) {
            $codes = array_values(array_unique(array_filter($c['codes_postaux'])));
            sort($codes);

            return ['commune' => $c['commune'], 'codes_postaux' => $codes];
        }, $trouvees));
    }

    public function parCodePostal(string $codePostal): array
    {
        if (!preg_match('/^\d{5}$/', $codePostal)) {
            return [];
        }
        $noms = [];
        foreach ($this->chercher(['q' => $codePostal, 'type' => 'municipality', 'limit' => 20]) as $lieu) {
            // Les arrondissements (« Paris 11e Arrondissement ») se rangent sous leur commune, lue sur les voies.
            if (($lieu['postcode'] ?? null) === $codePostal && !preg_match('/\d+(er|e) Arrondissement$/u', $lieu['name'] ?? '')) {
                $noms[] = (string) $lieu['name'];
            }
        }
        foreach ($this->chercher(['q' => 'rue', 'postcode' => $codePostal, 'limit' => 50]) as $lieu) {
            $noms[] = (string) ($lieu['city'] ?? '');
        }

        return array_values(array_unique(array_filter($noms)));
    }

    /** @return list<array<string, mixed>> les propriétés des lieux trouvés */
    private function chercher(array $requete): array
    {
        try {
            $reponse = $this->http->request('GET', self::ADRESSE, ['query' => $requete + ['index' => 'address'], 'timeout' => 8])->toArray();
        } catch (\Throwable $e) {
            throw Echec::traduisible('Le service de géocodage ne répond pas : %erreur%', ['%erreur%' => $e->getMessage()], $e);
        }

        return array_values(array_filter(array_map(fn ($f) => $f['properties'] ?? null, $reponse['features'] ?? []), 'is_array'));
    }

    /** « St-Herblain », « saint herblain » et « Saint-Herblain » se valent. */
    public static function cle(string $nom): string
    {
        $cle = trim((string) preg_replace('/[^a-z0-9]+/', ' ', u($nom)->ascii()->lower()->toString()));

        return (string) preg_replace(['/^st /', '/^ste /', '/ st /', '/ ste /'], ['saint ', 'sainte ', ' saint ', ' sainte '], $cle);
    }
}
