<?php

namespace App\Controller;

use App\Google\AutorisationGoogle;
use App\Langue\Traduisible;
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

    public function __construct(private readonly AutorisationGoogle $autorisation)
    {
    }

    #[Route('/google/connexion', name: 'google_connexion', methods: ['POST'])]
    public function connexion(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('google', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->autorisation->estConfiguree()) {
            $this->addFlash('erreur', 'Renseignez d’abord les identifiants de l’application Google.');

            return $this->redirectToRoute('parametres');
        }
        $etat = bin2hex(random_bytes(16));
        $request->getSession()->set('google_etat', $etat);
        $retour = (string) $request->request->get('retour');
        $request->getSession()->set('google_retour_vers', \in_array($retour, self::RETOURS, true) ? $retour : 'trimestres');

        return $this->redirect($this->autorisation->urlDeConsentement($this->adresseDeRetour(), $etat));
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
            $this->addFlash('erreur', 'L’ID client doit se terminer par .apps.googleusercontent.com.');

            return $this->redirectToRoute('parametres');
        }
        if ('' === $secret && !$this->autorisation->aUnSecret()) {
            $this->addFlash('erreur', 'Indiquez le code secret du client.');

            return $this->redirectToRoute('parametres');
        }
        $avait = $this->autorisation->estConnectee();
        $this->autorisation->changerIdentifiants($clientId, $secret);
        $this->autorisation->enregistrerCleApi((string) $request->request->get('cle_api'));
        $this->addFlash('succes', $avait && !$this->autorisation->estConnectee()
            ? 'Identifiants Google enregistrés. L’ID client a changé : reconnectez le compte Google.'
            : 'Identifiants Google enregistrés.');

        return $this->redirectToRoute('parametres');
    }

    #[Route('/google/retour', name: 'google_retour', methods: ['GET'])]
    public function retourDeGoogle(Request $request): Response
    {
        $etat = $request->getSession()->remove('google_etat');
        $vers = $request->getSession()->remove('google_retour_vers');
        $vers = \in_array($vers, self::RETOURS, true) ? $vers : 'trimestres';
        if (!$etat || !hash_equals($etat, (string) $request->query->get('state'))) {
            $this->addFlash('erreur', 'La connexion à Google n’a pas abouti. Recommencez.');

            return $this->redirectToRoute($vers);
        }
        if ($request->query->has('error')) {
            $this->addFlash('erreur', t('Google a refusé l’autorisation : %erreur%', ['%erreur%' => (string) $request->query->get('error')]));

            return $this->redirectToRoute($vers);
        }

        try {
            $this->autorisation->enregistrerLeCode((string) $request->query->get('code'), $this->adresseDeRetour());
            $this->addFlash('succes', 'Le compte Google est connecté.');
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('Google a refusé l’échange du code : %erreur%', ['%erreur%' => Traduisible::de($e)]));
        }

        return $this->redirectToRoute($vers);
    }

    /** Ce dont le sélecteur Google a besoin dans le navigateur. */
    #[Route('/google/selecteur', name: 'google_selecteur', methods: ['GET'])]
    public function selecteur(TranslatorInterface $traducteur): JsonResponse
    {
        if (!$this->autorisation->selecteurPret()) {
            return $this->pasEnCache(new JsonResponse(['erreur' => $traducteur->trans('Connectez le compte Google et renseignez la clé d’API dans les paramètres.')], 409));
        }
        try {
            $jeton = $this->autorisation->jetonAcces();
        } catch (\Throwable $e) {
            return $this->pasEnCache(new JsonResponse(['erreur' => $traducteur->trans('Google a refusé le jeton : %erreur%', ['%erreur%' => Traduisible::de($e)->trans($traducteur)])], 502));
        }

        return $this->pasEnCache(new JsonResponse([
            'jeton' => $jeton,
            'cle' => $this->autorisation->cleApi(),
            'projet' => $this->autorisation->numeroDeProjet(),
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
