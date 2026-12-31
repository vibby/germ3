<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class ConnexionController extends AbstractController
{
    #[Route('/connexion', name: 'connexion', methods: ['GET', 'POST'])]
    public function connexion(AuthenticationUtils $authentification, \Symfony\Component\HttpFoundation\Request $request): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('accueil');
        }
        $erreur = $authentification->getLastAuthenticationError();

        $reponse = $this->render('connexion/connexion.html.twig', [
            'identifiant' => $authentification->getLastUsername() ?: (string) $request->query->get('identifiant'),
            'erreur' => match (true) {
                null === $erreur => null,
                $erreur instanceof TooManyLoginAttemptsAuthenticationException => 'Too many attempts. Try again in a quarter of an hour.',
                default => 'Incorrect e-mail or password.',
            },
        ], new Response(status: null === $erreur ? 200 : 401));
        $reponse->headers->set('X-Robots-Tag', 'noindex');

        return $reponse;
    }

    /** Interceptée par le pare-feu. */
    #[Route('/deconnexion', name: 'deconnexion', methods: ['GET'])]
    public function deconnexion(): never
    {
        throw new \LogicException('Interceptée par le pare-feu.');
    }
}
