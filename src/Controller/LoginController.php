<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class LoginController extends AbstractController
{
    #[Route(['fr' => '/connexion', 'en' => '/en/login', 'de' => '/de/anmelden', 'es' => '/es/iniciar-sesion', 'pt' => '/pt/entrar'], name: 'login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authentification, \Symfony\Component\HttpFoundation\Request $request): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('schedule');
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
    #[Route(['fr' => '/deconnexion', 'en' => '/en/logout', 'de' => '/de/abmelden', 'es' => '/es/cerrar-sesion', 'pt' => '/pt/sair'], name: 'logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new \LogicException('Interceptée par le pare-feu.');
    }
}
