<?php

namespace App\Controller\Public;

use App\Controller\PrivatePage;
use App\Security\PasswordReset;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

/** A coordinator who forgot their password asks for a link by e-mail (Token\NewPasswordController). */
final class ForgottenPasswordController extends AbstractController
{
    use PrivatePage;

    public function __construct(private readonly PasswordReset $forgotten)
    {
    }

    #[Route(['fr' => '/fr/mot-de-passe-oublie', 'en' => '/en/forgot-password', 'de' => '/de/passwort-vergessen', 'es' => '/es/olvide-contrasena', 'pt' => '/pt/esqueci-senha'], name: 'forgot_password', methods: ['GET', 'POST'])]
    public function forgot(Request $request, LoggerInterface $logger): Response
    {
        $sent = false;
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('password_forgotten', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $this->forgotten->request((string) $request->request->get('email'));
                $sent = true;
            } catch (TransportExceptionInterface $e) {
                $logger->error('Password e-mail not sent: {error}', ['error' => $e->getMessage()]);
                $error = 'The e-mail could not be sent. Try again later, or ask another coordinator.';
            }
        }

        return self::protect($this->render('password/forgot.html.twig', ['sent' => $sent, 'error' => $error]));
    }
}
