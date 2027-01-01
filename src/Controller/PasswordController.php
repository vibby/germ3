<?php

namespace App\Controller;

use App\Security\PasswordReset;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

final class PasswordController extends AbstractController
{
    public function __construct(private readonly PasswordReset $forgotten)
    {
    }

    #[Route(['fr' => '/mot-de-passe-oublie', 'en' => '/en/forgot-password', 'de' => '/de/passwort-vergessen', 'es' => '/es/olvide-contrasena', 'pt' => '/pt/esqueci-senha'], name: 'forgot_password', methods: ['GET', 'POST'])]
    public function forgot(Request $request, LoggerInterface $logger): Response
    {
        $sent = false;
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('mot_de_passe_oublie', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $this->forgotten->request((string) $request->request->get('email'));
                $sent = true;
            } catch (TransportExceptionInterface $e) {
                $logger->error('E-mail de mot de passe non envoyé : {erreur}', ['erreur' => $e->getMessage()]);
                $error = 'The e-mail could not be sent. Try again later, or ask another coordinator.';
            }
        }

        return self::protect($this->render('password/forgot.html.twig', ['envoye' => $sent, 'erreur' => $error]));
    }

    #[Route(['fr' => '/mot-de-passe/{token}', 'en' => '/en/password/{token}', 'de' => '/de/passwort/{token}', 'es' => '/es/contrasena/{token}', 'pt' => '/pt/senha/{token}'], name: 'new_password', requirements: ['token' => '[A-Za-z0-9_-]{20,}'], methods: ['GET', 'POST'])]
    public function new(string $token, Request $request): Response
    {
        $found = $this->forgotten->find($token);
        if (null === $found) {
            return self::protect($this->render('password/expired.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('mot_de_passe_nouveau', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $password = (string) $request->request->get('mot_de_passe');
            $error = match (true) {
                mb_strlen($password) < PersonController::MIN_PASSWORD_LENGTH => t('The password must have at least %n% characters.', ['%n%' => PersonController::MIN_PASSWORD_LENGTH]),
                $password !== (string) $request->request->get('confirmation') => 'The two entries are different.',
                default => null,
            };
            if (null === $error) {
                $person = $this->forgotten->change($found, $password);
                $this->addFlash('success', 'Password changed. Log in with the new one.');

                return $this->redirectToRoute('login', ['identifiant' => $person->getEmail()]);
            }
        }

        return self::protect($this->render('password/new.html.twig', [
            'prenom' => $found->getPerson()->getFirstName(),
            'email' => $found->getPerson()->getEmail(),
            'erreur' => $error,
            'minimum' => PersonController::MIN_PASSWORD_LENGTH,
        ], new Response(status: null === $error ? 200 : 422)));
    }

    /** Pages hors session : ni moteur de recherche, ni cache, ni adresse transmise. */
    private static function protect(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
