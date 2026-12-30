<?php

namespace App\Controller;

use App\Entity\Personne;
use App\Repository\PersonneRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * La carte des personnes, d'après leurs coordonnées GPS. Réservée aux super
 * admins (comme la liste des personnes). Le fond de carte vient d'OpenStreetMap :
 * le navigateur ne lui envoie que les zones affichées, jamais les noms.
 */
final class CarteController extends AbstractController
{
    /** Le fond de carte, seul site extérieur que la page peut joindre. */
    public const TUILES = 'https://tile.openstreetmap.org';

    public function __construct(private readonly PersonneRepository $personnes)
    {
    }

    #[Route('/carte', name: 'carte', methods: ['GET'])]
    public function carte(): Response
    {
        $placees = $sansPosition = [];
        $sansAdresse = 0;
        foreach ($this->personnes->findBy([], ['nom' => 'ASC']) as $personne) {
            if ($personne->aDesCoordonnees()) {
                $placees[] = $personne;
            } elseif (null !== $personne->getAdresse()) {
                $sansPosition[] = $personne;
            } else {
                ++$sansAdresse;
            }
        }
        $points = array_map(fn (Personne $p) => [
            'id' => $p->getId(),
            'nom' => $p->getNom(),
            'adresse' => $p->getAdresse(),
            'roles' => array_map(fn ($r) => $r->getLibelle(), $p->getRoles()),
            'lat' => $p->getLatitude(),
            'lon' => $p->getLongitude(),
            'fiche' => $this->generateUrl('personne_modifier', ['id' => $p->getId()]),
        ], $placees);

        $reponse = $this->render('carte/carte.html.twig', [
            'points' => $points,
            'sans_position' => $sansPosition,
            'sans_adresse' => $sansAdresse,
            'tuiles' => self::TUILES,
        ]);
        // Les tuiles d'OpenStreetMap, et rien d'autre.
        $reponse->headers->set('Content-Security-Policy', "frame-ancestors 'none'; img-src 'self' data: ".self::TUILES);

        return $reponse;
    }
}
