<?php

namespace App\Controller\Public;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class LoginController extends AbstractController
{
    #[Route(['fr' => '/fr/connexion', 'en' => '/en/login', 'de' => '/de/anmelden', 'es' => '/es/iniciar-sesion', 'pt' => '/pt/entrar'], name: 'login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authentication, \Symfony\Component\HttpFoundation\Request $request): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('schedule');
        }
        $error = $authentication->getLastAuthenticationError();

        $response = $this->render('login/login.html.twig', [
            'username' => $authentication->getLastUsername() ?: (string) $request->query->get('username'),
            'error' => match (true) {
                null === $error => null,
                $error instanceof TooManyLoginAttemptsAuthenticationException => 'Too many attempts. Try again in a quarter of an hour.',
                default => 'Incorrect e-mail or password.',
            },
        ], new Response(status: null === $error ? 200 : 401));
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /** Intercepted by the firewall. */
    #[Route(['fr' => '/fr/deconnexion', 'en' => '/en/logout', 'de' => '/de/abmelden', 'es' => '/es/cerrar-sesion', 'pt' => '/pt/sair'], name: 'logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new \LogicException('Interceptée par le pare-feu.');
    }
}
