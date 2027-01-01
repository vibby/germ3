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

    public function __construct(private readonly GoogleAuthorization $authorization)
    {
    }

    #[Route(['fr' => '/google/connexion', 'en' => '/en/google/login', 'de' => '/de/google/anmelden', 'es' => '/es/google/iniciar-sesion', 'pt' => '/pt/google/entrar'], name: 'google_connect', methods: ['POST'])]
    public function connect(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('google', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->authorization->isConfigured()) {
            $this->addFlash('error', 'First fill in the Google application credentials.');

            return $this->redirectToRoute('settings');
        }
        $state = bin2hex(random_bytes(16));
        $request->getSession()->set('google_etat', $state);
        $back = (string) $request->request->get('retour');
        $request->getSession()->set('google_retour_vers', \in_array($back, self::RETURN_ROUTES, true) ? $back : 'quarters');

        return $this->redirect($this->authorization->consentUrl($this->callbackUrl(), $state));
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
            $this->addFlash('error', 'The client ID must end with .apps.googleusercontent.com.');

            return $this->redirectToRoute('settings');
        }
        if ('' === $secret && !$this->authorization->hasSecret()) {
            $this->addFlash('error', 'Enter the client secret.');

            return $this->redirectToRoute('settings');
        }
        $had = $this->authorization->isConnected();
        $this->authorization->changeCredentials($clientId, $secret);
        $this->authorization->saveApiKey((string) $request->request->get('cle_api'));
        $this->addFlash('success', $had && !$this->authorization->isConnected()
            ? 'Google credentials saved. The client ID has changed: reconnect the Google account.'
            : 'Google credentials saved.');

        return $this->redirectToRoute('settings');
    }

    #[Route('/google/retour', name: 'google_callback', methods: ['GET'])]
    public function callback(Request $request): Response
    {
        $state = $request->getSession()->remove('google_etat');
        $to = $request->getSession()->remove('google_retour_vers');
        $to = \in_array($to, self::RETURN_ROUTES, true) ? $to : 'quarters';
        if (!$state || !hash_equals($state, (string) $request->query->get('state'))) {
            $this->addFlash('error', 'The connection to Google did not succeed. Start again.');

            return $this->redirectToRoute($to);
        }
        if ($request->query->has('error')) {
            $this->addFlash('error', t('Google refused the authorisation: %erreur%', ['%erreur%' => (string) $request->query->get('error')]));

            return $this->redirectToRoute($to);
        }

        try {
            $this->authorization->saveCode((string) $request->query->get('code'), $this->callbackUrl());
            $this->addFlash('success', 'The Google account is connected.');
        } catch (\Throwable $e) {
            $this->addFlash('error', t('Google refused the code exchange: %erreur%', ['%erreur%' => Translatable::of($e)]));
        }

        return $this->redirectToRoute($to);
    }

    /** Ce dont le sélecteur Google a besoin dans le navigateur. */
    #[Route(['fr' => '/google/selecteur', 'en' => '/en/google/picker', 'de' => '/de/google/auswahl', 'es' => '/es/google/selector', 'pt' => '/pt/google/seletor'], name: 'google_picker', methods: ['GET'])]
    public function picker(TranslatorInterface $translator): JsonResponse
    {
        if (!$this->authorization->pickerReady()) {
            return $this->noCache(new JsonResponse(['erreur' => $translator->trans('Connect the Google account and fill in the API key in the settings.')], 409));
        }
        try {
            $token = $this->authorization->accessToken();
        } catch (\Throwable $e) {
            return $this->noCache(new JsonResponse(['erreur' => $translator->trans('Google refused the token: %erreur%', ['%erreur%' => Translatable::of($e)->trans($translator)])], 502));
        }

        return $this->noCache(new JsonResponse([
            'jeton' => $token,
            'cle' => $this->authorization->apiKey(),
            'projet' => $this->authorization->projectNumber(),
        ]));
    }

    private function noCache(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function callbackUrl(): string
    {
        return $this->generateUrl('google_callback', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
