<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** L'ancienne adresse de la carte : elle est devenue une présentation de la page Personnes. */
final class MapController extends AbstractController
{
    #[Route(['fr' => '/carte', 'en' => '/en/map', 'de' => '/de/karte', 'es' => '/es/mapa', 'pt' => '/pt/mapa'], name: 'map', methods: ['GET'])]
    public function map(Request $request): RedirectResponse
    {
        return $this->redirectToRoute('people', array_filter(['vue' => 'carte', 'personne' => $request->query->getString('personne')]), 301);
    }
}
