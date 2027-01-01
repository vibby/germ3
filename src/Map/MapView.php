<?php

namespace App\Map;

use App\Entity\Person;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What the people map shows (People page, "Map" view): the people placed,
 * those whose address was not found, the number without an address, and the
 * church. The base map comes from OpenStreetMap: the browser sends it only
 * the areas shown, never the names.
 */
final class MapView
{
    /** The base map, the only outside site the page can reach. */
    public const TILES = 'https://tile.openstreetmap.org';

    public function __construct(private readonly UrlGeneratorInterface $urls, private readonly Church $church)
    {
    }

    /**
     * @param list<\App\Entity\Person> $people
     *
     * @return array{points: list<array<string, mixed>>, without_position: list<\App\Entity\Person>, without_address: int, church: ?array{address: string, lat: float, lon: float}, tiles: string}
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

    /** OpenStreetMap's tiles, and nothing else. */
    public static function escape(Response $response): Response
    {
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'; img-src 'self' data: ".self::TILES);

        return $response;
    }
}
