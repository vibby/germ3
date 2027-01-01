<?php

namespace App\Map;

use App\Entity\Person;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Ce que montre la carte des personnes (page Personnes, présentation
 * « Carte ») : les personnes placées, celles dont l'adresse n'a pas été
 * trouvée, le nombre sans adresse, et l'église. Le fond de carte vient
 * d'OpenStreetMap : le navigateur ne lui envoie que les zones affichées,
 * jamais les noms.
 */
final class MapView
{
    /** Le fond de carte, seul site extérieur que la page peut joindre. */
    public const TILES = 'https://tile.openstreetmap.org';

    public function __construct(private readonly UrlGeneratorInterface $urls, private readonly Church $church)
    {
    }

    /**
     * @param list<\App\Entity\Person> $people
     *
     * @return array{points: list<array<string, mixed>>, sans_position: list<\App\Entity\Person>, sans_adresse: int, eglise: ?array{adresse: string, lat: float, lon: float}, tuiles: string}
     */
    public function of(array $people): array
    {
        $points = $withoutPosition = [];
        $withoutAddress = 0;
        foreach ($people as $p) {
            if ($p->hasCoordinates()) {
                $points[] = [
                    'id' => $p->getId(),
                    'name' => $p->getFullName(),
                    'address' => $p->getAddress(),
                    'roles' => array_map(fn ($r) => $r->getLabel(), $p->getRoles()),
                    'lat' => $p->getLatitude(),
                    'lon' => $p->getLongitude(),
                    'record' => $this->urls->generate('person_edit', ['id' => $p->getId()]),
                ];
            } elseif (null !== $p->getAddress()) {
                $withoutPosition[] = $p;
            } else {
                ++$withoutAddress;
            }
        }

        return ['points' => $points, 'without_position' => $withoutPosition, 'without_address' => $withoutAddress, 'church' => $this->church->position(), 'tiles' => self::TILES];
    }

    /** Les tuiles d'OpenStreetMap, et rien d'autre. */
    public static function escape(Response $response): Response
    {
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'; img-src 'self' data: ".self::TILES);

        return $response;
    }
}
