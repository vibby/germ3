<?php

namespace App\Controller;

use App\Google\GoogleAuthorization;
use App\Language\Translatable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function Symfony\Component\Translation\t;

final class GoogleController extends AbstractController
{
    /** Pages où revenir après la connexion. */
    private const RETURN_ROUTES = ['quarters', 'settings'];

    public function __construct(private readonly GoogleAuthorization $autorisation)
    {
    }

    #[Route(['fr' => '/google/connexion', 'en' => '/en/google/login', 'de' => '/de/google/anmelden', 'es' => '/es/google/iniciar-sesion', 'pt' => '/pt/google/entrar'], name: 'google_connect', methods: ['POST'])]
    public function connect(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('google', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->autorisation->isConfigured()) {
            $this->addFlash('erreur', 'First fill in the Google application credentials.');

            return $this->redirectToRoute('settings');
        }
        $etat = bin2hex(random_bytes(16));
        $request->getSession()->set('google_etat', $etat);
        $retour = (string) $request->request->get('retour');
        $request->getSession()->set('google_retour_vers', \in_array($retour, self::RETURN_ROUTES, true) ? $retour : 'quarters');

        return $this->redirect($this->autorisation->consentUrl($this->callbackUrl(), $etat));
    }

    #[Route(['fr' => '/google/identifiants', 'en' => '/en/google/credentials', 'de' => '/de/google/zugangsdaten', 'es' => '/es/google/credenciales', 'pt' => '/pt/google/credenciais'], name: 'google_credentials', methods: ['POST'])]
    public function credentials(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('google_identifiants', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $clientId = trim((string) $request->request->get('client_id'));
        $secret = trim((string) $request->request->get('client_secret'));
        if (!preg_match('/^[\w.-]+\.apps\.googleusercontent\.com$/', $clientId)) {
            $this->addFlash('erreur', 'The client ID must end with .apps.googleusercontent.com.');

            return $this->redirectToRoute('settings');
        }
        if ('' === $secret && !$this->autorisation->hasSecret()) {
            $this->addFlash('erreur', 'Enter the client secret.');

            return $this->redirectToRoute('settings');
        }
        $avait = $this->autorisation->isConnected();
        $this->autorisation->changeCredentials($clientId, $secret);
        $this->autorisation->saveApiKey((string) $request->request->get('cle_api'));
        $this->addFlash('succes', $avait && !$this->autorisation->isConnected()
            ? 'Google credentials saved. The client ID has changed: reconnect the Google account.'
            : 'Google credentials saved.');

        return $this->redirectToRoute('settings');
    }

    #[Route('/google/retour', name: 'google_callback', methods: ['GET'])]
    public function callback(Request $request): Response
    {
        $etat = $request->getSession()->remove('google_etat');
        $vers = $request->getSession()->remove('google_retour_vers');
        $vers = \in_array($vers, self::RETURN_ROUTES, true) ? $vers : 'quarters';
        if (!$etat || !hash_equals($etat, (string) $request->query->get('state'))) {
            $this->addFlash('erreur', 'The connection to Google did not succeed. Start again.');

            return $this->redirectToRoute($vers);
        }
        if ($request->query->has('error')) {
            $this->addFlash('erreur', t('Google refused the authorisation: %erreur%', ['%erreur%' => (string) $request->query->get('error')]));

            return $this->redirectToRoute($vers);
        }

        try {
            $this->autorisation->saveCode((string) $request->query->get('code'), $this->callbackUrl());
            $this->addFlash('succes', 'The Google account is connected.');
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('Google refused the code exchange: %erreur%', ['%erreur%' => Translatable::of($e)]));
        }

        return $this->redirectToRoute($vers);
    }

    /** Ce dont le sélecteur Google a besoin dans le navigateur. */
    #[Route(['fr' => '/google/selecteur', 'en' => '/en/google/picker', 'de' => '/de/google/auswahl', 'es' => '/es/google/selector', 'pt' => '/pt/google/seletor'], name: 'google_picker', methods: ['GET'])]
    public function picker(TranslatorInterface $traducteur): JsonResponse
    {
        if (!$this->autorisation->pickerReady()) {
            return $this->noCache(new JsonResponse(['erreur' => $traducteur->trans('Connect the Google account and fill in the API key in the settings.')], 409));
        }
        try {
            $jeton = $this->autorisation->accessToken();
        } catch (\Throwable $e) {
            return $this->noCache(new JsonResponse(['erreur' => $traducteur->trans('Google refused the token: %erreur%', ['%erreur%' => Translatable::of($e)->trans($traducteur)])], 502));
        }

        return $this->noCache(new JsonResponse([
            'jeton' => $jeton,
            'cle' => $this->autorisation->apiKey(),
            'projet' => $this->autorisation->projectNumber(),
        ]));
    }

    private function noCache(JsonResponse $reponse): JsonResponse
    {
        $reponse->headers->set('Cache-Control', 'no-store');

        return $reponse;
    }

    private function callbackUrl(): string
    {
        return $this->generateUrl('google_callback', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
