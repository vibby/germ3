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
    public function __construct(private readonly PasswordReset $oubli)
    {
    }

    #[Route(['fr' => '/mot-de-passe-oublie', 'en' => '/en/forgot-password', 'de' => '/de/passwort-vergessen', 'es' => '/es/olvide-contrasena', 'pt' => '/pt/esqueci-senha'], name: 'forgot_password', methods: ['GET', 'POST'])]
    public function forgot(Request $request, LoggerInterface $logger): Response
    {
        $envoye = false;
        $erreur = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('mot_de_passe_oublie', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $this->oubli->request((string) $request->request->get('email'));
                $envoye = true;
            } catch (TransportExceptionInterface $e) {
                $logger->error('E-mail de mot de passe non envoyé : {erreur}', ['erreur' => $e->getMessage()]);
                $erreur = 'The e-mail could not be sent. Try again later, or ask another coordinator.';
            }
        }

        return self::protect($this->render('mot_de_passe/oublie.html.twig', ['envoye' => $envoye, 'erreur' => $erreur]));
    }

    #[Route(['fr' => '/mot-de-passe/{jeton}', 'en' => '/en/password/{jeton}', 'de' => '/de/passwort/{jeton}', 'es' => '/es/contrasena/{jeton}', 'pt' => '/pt/senha/{jeton}'], name: 'new_password', requirements: ['jeton' => '[A-Za-z0-9_-]{20,}'], methods: ['GET', 'POST'])]
    public function new(string $jeton, Request $request): Response
    {
        $trouve = $this->oubli->find($jeton);
        if (null === $trouve) {
            return self::protect($this->render('mot_de_passe/expire.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }
        $erreur = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('mot_de_passe_nouveau', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $motDePasse = (string) $request->request->get('mot_de_passe');
            $erreur = match (true) {
                mb_strlen($motDePasse) < PersonController::MIN_PASSWORD_LENGTH => t('The password must have at least %n% characters.', ['%n%' => PersonController::MIN_PASSWORD_LENGTH]),
                $motDePasse !== (string) $request->request->get('confirmation') => 'The two entries are different.',
                default => null,
            };
            if (null === $erreur) {
                $personne = $this->oubli->change($trouve, $motDePasse);
                $this->addFlash('succes', 'Password changed. Log in with the new one.');

                return $this->redirectToRoute('login', ['identifiant' => $personne->getEmail()]);
            }
        }

        return self::protect($this->render('mot_de_passe/nouveau.html.twig', [
            'prenom' => $trouve->getPerson()->getFirstName(),
            'email' => $trouve->getPerson()->getEmail(),
            'erreur' => $erreur,
            'minimum' => PersonController::MIN_PASSWORD_LENGTH,
        ], new Response(status: null === $erreur ? 200 : 422)));
    }

    /** Pages hors session : ni moteur de recherche, ni cache, ni adresse transmise. */
    private static function protect(Response $reponse): Response
    {
        $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $reponse->headers->set('Referrer-Policy', 'no-referrer');
        $reponse->setPrivate();
        $reponse->headers->addCacheControlDirective('no-store');

        return $reponse;
    }
}
