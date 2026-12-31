<?php

namespace App\Controller;

use App\Security\MotDePasseOublie;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

final class MotDePasseController extends AbstractController
{
    public function __construct(private readonly MotDePasseOublie $oubli)
    {
    }

    #[Route('/mot-de-passe-oublie', name: 'mot_de_passe_oublie', methods: ['GET', 'POST'])]
    public function oublie(Request $request, LoggerInterface $logger): Response
    {
        $envoye = false;
        $erreur = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('mot_de_passe_oublie', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $this->oubli->demander((string) $request->request->get('email'));
                $envoye = true;
            } catch (TransportExceptionInterface $e) {
                $logger->error('E-mail de mot de passe non envoyé : {erreur}', ['erreur' => $e->getMessage()]);
                $erreur = 'L’e-mail n’a pas pu partir. Réessayez plus tard, ou demandez à un autre responsable.';
            }
        }

        return self::proteger($this->render('mot_de_passe/oublie.html.twig', ['envoye' => $envoye, 'erreur' => $erreur]));
    }

    #[Route('/mot-de-passe/{jeton}', name: 'mot_de_passe_nouveau', requirements: ['jeton' => '[A-Za-z0-9_-]{20,}'], methods: ['GET', 'POST'])]
    public function nouveau(string $jeton, Request $request): Response
    {
        $trouve = $this->oubli->trouver($jeton);
        if (null === $trouve) {
            return self::proteger($this->render('mot_de_passe/expire.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }
        $erreur = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('mot_de_passe_nouveau', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $motDePasse = (string) $request->request->get('mot_de_passe');
            $erreur = match (true) {
                mb_strlen($motDePasse) < PersonneController::MOT_DE_PASSE_MIN => t('Le mot de passe doit avoir au moins %n% caractères.', ['%n%' => PersonneController::MOT_DE_PASSE_MIN]),
                $motDePasse !== (string) $request->request->get('confirmation') => 'Les deux saisies sont différentes.',
                default => null,
            };
            if (null === $erreur) {
                $personne = $this->oubli->changer($trouve, $motDePasse);
                $this->addFlash('succes', 'Mot de passe changé. Connectez-vous avec le nouveau.');

                return $this->redirectToRoute('connexion', ['identifiant' => $personne->getEmail()]);
            }
        }

        return self::proteger($this->render('mot_de_passe/nouveau.html.twig', [
            'prenom' => $trouve->getPersonne()->getPrenom(),
            'email' => $trouve->getPersonne()->getEmail(),
            'erreur' => $erreur,
            'minimum' => PersonneController::MOT_DE_PASSE_MIN,
        ], new Response(status: null === $erreur ? 200 : 422)));
    }

    /** Pages hors session : ni moteur de recherche, ni cache, ni adresse transmise. */
    private static function proteger(Response $reponse): Response
    {
        $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $reponse->headers->set('Referrer-Policy', 'no-referrer');
        $reponse->setPrivate();
        $reponse->headers->addCacheControlDirective('no-store');

        return $reponse;
    }
}
