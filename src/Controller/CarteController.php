<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** L'ancienne adresse de la carte : elle est devenue une présentation de la page Personnes. */
final class CarteController extends AbstractController
{
    #[Route('/carte', name: 'carte', methods: ['GET'])]
    public function carte(Request $request): RedirectResponse
    {
        return $this->redirectToRoute('personnes', array_filter(['vue' => 'carte', 'personne' => $request->query->getString('personne')]), 301);
    }
}
