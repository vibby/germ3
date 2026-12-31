<?php

namespace App\Carte;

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
final class Plan
{
    /** Le fond de carte, seul site extérieur que la page peut joindre. */
    public const TUILES = 'https://tile.openstreetmap.org';

    public function __construct(private readonly UrlGeneratorInterface $urls, private readonly Eglise $eglise)
    {
    }

    /**
     * @param list<\App\Entity\Person> $personnes
     *
     * @return array{points: list<array<string, mixed>>, sans_position: list<\App\Entity\Person>, sans_adresse: int, eglise: ?array{adresse: string, lat: float, lon: float}, tuiles: string}
     */
    public function de(array $personnes): array
    {
        $points = $sansPosition = [];
        $sansAdresse = 0;
        foreach ($personnes as $p) {
            if ($p->hasCoordinates()) {
                $points[] = [
                    'id' => $p->getId(),
                    'nom' => $p->getFullName(),
                    'adresse' => $p->getAddress(),
                    'roles' => array_map(fn ($r) => $r->getLabel(), $p->getRoles()),
                    'lat' => $p->getLatitude(),
                    'lon' => $p->getLongitude(),
                    'fiche' => $this->urls->generate('personne_modifier', ['id' => $p->getId()]),
                ];
            } elseif (null !== $p->getAddress()) {
                $sansPosition[] = $p;
            } else {
                ++$sansAdresse;
            }
        }

        return ['points' => $points, 'sans_position' => $sansPosition, 'sans_adresse' => $sansAdresse, 'eglise' => $this->eglise->position(), 'tuiles' => self::TUILES];
    }

    /** Les tuiles d'OpenStreetMap, et rien d'autre. */
    public static function proteger(Response $reponse): Response
    {
        $reponse->headers->set('Content-Security-Policy', "frame-ancestors 'none'; img-src 'self' data: ".self::TUILES);

        return $reponse;
    }
}
