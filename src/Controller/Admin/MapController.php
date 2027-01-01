<?php

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** The map's old address: it has become a view of the People page. */
final class MapController extends AbstractController
{
    #[Route(['fr' => '/fr/carte', 'en' => '/en/map', 'de' => '/de/karte', 'es' => '/es/mapa', 'pt' => '/pt/mapa'], name: 'map', methods: ['GET'])]
    public function map(Request $request): RedirectResponse
    {
        return $this->redirectToRoute('people', array_filter(['view' => 'map', 'person' => $request->query->getString('person')]), 301);
    }
}
