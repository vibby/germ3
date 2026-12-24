<?php

namespace App\Controller;

use App\Google\AutorisationGoogle;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class GoogleController extends AbstractController
{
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
            $this->addFlash('erreur', 'Renseignez d’abord GOOGLE_CLIENT_ID et GOOGLE_CLIENT_SECRET dans la configuration.');

            return $this->redirectToRoute('trimestres');
        }
        $etat = bin2hex(random_bytes(16));
        $request->getSession()->set('google_etat', $etat);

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

            return $this->redirectToRoute('trimestres');
        }
        if ('' === $secret && !$this->autorisation->aUnSecret()) {
            $this->addFlash('erreur', 'Indiquez le code secret du client.');

            return $this->redirectToRoute('trimestres');
        }
        $avait = $this->autorisation->estConnectee();
        $this->autorisation->changerIdentifiants($clientId, $secret);
        $this->addFlash('succes', $avait && !$this->autorisation->estConnectee()
            ? 'Identifiants Google enregistrés. L’ID client a changé : reconnectez le compte Google.'
            : 'Identifiants Google enregistrés.');

        return $this->redirectToRoute('trimestres');
    }

    #[Route('/google/retour', name: 'google_retour', methods: ['GET'])]
    public function retourDeGoogle(Request $request): Response
    {
        $etat = $request->getSession()->remove('google_etat');
        if (!$etat || !hash_equals($etat, (string) $request->query->get('state'))) {
            $this->addFlash('erreur', 'La connexion à Google n’a pas abouti. Recommencez.');

            return $this->redirectToRoute('trimestres');
        }
        if ($request->query->has('error')) {
            $this->addFlash('erreur', 'Google a refusé l’autorisation : '.$request->query->get('error'));

            return $this->redirectToRoute('trimestres');
        }

        try {
            $this->autorisation->enregistrerLeCode((string) $request->query->get('code'), $this->adresseDeRetour());
            $this->addFlash('succes', 'Le compte Google est connecté.');
        } catch (\Throwable $e) {
            $this->addFlash('erreur', 'Google a refusé l’échange du code : '.$e->getMessage());
        }

        return $this->redirectToRoute('trimestres');
    }

    private function adresseDeRetour(): string
    {
        return $this->generateUrl('google_retour', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
