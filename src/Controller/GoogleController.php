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
    private const RETOURS = ['trimestres', 'parametres'];

    public function __construct(private readonly GoogleAuthorization $autorisation)
    {
    }

    #[Route('/google/connexion', name: 'google_connexion', methods: ['POST'])]
    public function connexion(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('google', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->autorisation->isConfigured()) {
            $this->addFlash('erreur', 'First fill in the Google application credentials.');

            return $this->redirectToRoute('parametres');
        }
        $etat = bin2hex(random_bytes(16));
        $request->getSession()->set('google_etat', $etat);
        $retour = (string) $request->request->get('retour');
        $request->getSession()->set('google_retour_vers', \in_array($retour, self::RETOURS, true) ? $retour : 'trimestres');

        return $this->redirect($this->autorisation->consentUrl($this->adresseDeRetour(), $etat));
    }

    #[Route('/google/identifiants', name: 'google_identifiants', methods: ['POST'])]
    public function identifiants(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('google_identifiants', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $clientId = trim((string) $request->request->get('client_id'));
        $secret = trim((string) $request->request->get('client_secret'));
        if (!preg_match('/^[\w.-]+\.apps\.googleusercontent\.com$/', $clientId)) {
            $this->addFlash('erreur', 'The client ID must end with .apps.googleusercontent.com.');

            return $this->redirectToRoute('parametres');
        }
        if ('' === $secret && !$this->autorisation->hasSecret()) {
            $this->addFlash('erreur', 'Enter the client secret.');

            return $this->redirectToRoute('parametres');
        }
        $avait = $this->autorisation->isConnected();
        $this->autorisation->changeCredentials($clientId, $secret);
        $this->autorisation->saveApiKey((string) $request->request->get('cle_api'));
        $this->addFlash('succes', $avait && !$this->autorisation->isConnected()
            ? 'Google credentials saved. The client ID has changed: reconnect the Google account.'
            : 'Google credentials saved.');

        return $this->redirectToRoute('parametres');
    }

    #[Route('/google/retour', name: 'google_retour', methods: ['GET'])]
    public function retourDeGoogle(Request $request): Response
    {
        $etat = $request->getSession()->remove('google_etat');
        $vers = $request->getSession()->remove('google_retour_vers');
        $vers = \in_array($vers, self::RETOURS, true) ? $vers : 'trimestres';
        if (!$etat || !hash_equals($etat, (string) $request->query->get('state'))) {
            $this->addFlash('erreur', 'The connection to Google did not succeed. Start again.');

            return $this->redirectToRoute($vers);
        }
        if ($request->query->has('error')) {
            $this->addFlash('erreur', t('Google refused the authorisation: %erreur%', ['%erreur%' => (string) $request->query->get('error')]));

            return $this->redirectToRoute($vers);
        }

        try {
            $this->autorisation->saveCode((string) $request->query->get('code'), $this->adresseDeRetour());
            $this->addFlash('succes', 'The Google account is connected.');
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('Google refused the code exchange: %erreur%', ['%erreur%' => Translatable::of($e)]));
        }

        return $this->redirectToRoute($vers);
    }

    /** Ce dont le sélecteur Google a besoin dans le navigateur. */
    #[Route('/google/selecteur', name: 'google_selecteur', methods: ['GET'])]
    public function selecteur(TranslatorInterface $traducteur): JsonResponse
    {
        if (!$this->autorisation->pickerReady()) {
            return $this->pasEnCache(new JsonResponse(['erreur' => $traducteur->trans('Connect the Google account and fill in the API key in the settings.')], 409));
        }
        try {
            $jeton = $this->autorisation->accessToken();
        } catch (\Throwable $e) {
            return $this->pasEnCache(new JsonResponse(['erreur' => $traducteur->trans('Google refused the token: %erreur%', ['%erreur%' => Translatable::of($e)->trans($traducteur)])], 502));
        }

        return $this->pasEnCache(new JsonResponse([
            'jeton' => $jeton,
            'cle' => $this->autorisation->apiKey(),
            'projet' => $this->autorisation->projectNumber(),
        ]));
    }

    private function pasEnCache(JsonResponse $reponse): JsonResponse
    {
        $reponse->headers->set('Cache-Control', 'no-store');

        return $reponse;
    }

    private function adresseDeRetour(): string
    {
        return $this->generateUrl('google_retour', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
