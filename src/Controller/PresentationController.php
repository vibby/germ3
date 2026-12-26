<?php

namespace App\Controller;

use App\Confidentialite\Coordonnees;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Page d'accueil publique : ce qu'est l'application, pour les bénévoles, Google et Meta. */
final class PresentationController extends AbstractController
{
    #[Route('/', name: 'presentation', methods: ['GET'])]
    public function page(Coordonnees $coordonnees): Response
    {
        return $this->render('presentation/page.html.twig', ['coordonnees' => $coordonnees]);
    }
}
