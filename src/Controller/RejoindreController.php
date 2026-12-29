<?php

namespace App\Controller;

use App\Confidentialite\Coordonnees;
use App\Entity\DemandeInscription;
use App\Messagerie\DemandesInscription;
use App\Repository\PersonneRepository;
use App\Security\Responsable;
use App\Whatsapp\EnvoiRefuse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

final class RejoindreController extends AbstractController
{
    public function __construct(private readonly DemandesInscription $demandes)
    {
    }

    /**
     * Page publique : une personne demande à recevoir les messages du planning.
     * La réponse est la même que l'adresse soit connue ou non.
     */
    #[Route('/rejoindre', name: 'rejoindre', methods: ['GET', 'POST'])]
    public function demander(Request $request, Coordonnees $coordonnees, RateLimiterFactory $rejoindreLimiter): Response
    {
        $saisie = ['nom' => '', 'email' => ''];
        $erreur = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('rejoindre', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $saisie = [
                'nom' => trim((string) $request->request->get('nom')),
                'email' => mb_strtolower(trim((string) $request->request->get('email'))),
            ];
            $erreur = $this->demandes->refus($saisie['nom'], $saisie['email']);
            // Champ invisible : seuls les robots le remplissent. Ils croient avoir réussi.
            $robot = '' !== (string) $request->request->get('site_web');
            if (null === $erreur && !$robot) {
                if (!$rejoindreLimiter->create((string) $request->getClientIp())->consume()->isAccepted()) {
                    $erreur = 'Trop de demandes depuis cette connexion. Réessaie dans une heure.';
                } else {
                    $this->demandes->demander($saisie['nom'], $saisie['email']);
                }
            }
            if (null === $erreur) {
                return $this->redirectToRoute('rejoindre', ['envoye' => 1], Response::HTTP_SEE_OTHER);
            }
        }

        $reponse = $this->render('rejoindre/page.html.twig', [
            'coordonnees' => $coordonnees,
            'saisie' => $saisie,
            'erreur' => $erreur,
            'envoye' => $request->query->has('envoye'),
        ], new Response('', null === $erreur ? 200 : 422));
        $reponse->headers->set('X-Robots-Tag', 'noindex');

        return $reponse;
    }

    #[Route('/personnes/demandes/{id}/valider', name: 'demande_valider', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function valider(DemandeInscription $demande, Request $request, PersonneRepository $personnes): Response
    {
        if (!$this->isCsrfTokenValid('demande_inscription', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $idFiche = (int) $request->request->get('personne');
        $fiche = 0 === $idFiche ? null : $personnes->find($idFiche);
        $utilisateur = $this->getUser();
        try {
            $personne = $this->demandes->valider($demande, $fiche, $utilisateur instanceof Responsable ? mb_convert_case($utilisateur->getNom(), \MB_CASE_TITLE) : 'Un responsable du planning');
            $this->addFlash('succes', sprintf('Demande validée : %s a reçu l’e-mail pour choisir comment recevoir les messages.', mb_convert_case($personne->getNom(), \MB_CASE_TITLE)));
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('erreur', $e->getMessage());
        } catch (EnvoiRefuse $e) {
            $this->addFlash('erreur', 'La fiche est enregistrée, mais l’e-mail n’est pas parti : '.$e->getMessage().' Renvoyez l’invitation depuis la fiche.');
        }

        return $this->redirectToRoute('personnes', ['_fragment' => 'demandes']);
    }

    #[Route('/personnes/demandes/{id}/refuser', name: 'demande_refuser', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function refuser(DemandeInscription $demande, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('demande_inscription', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->demandes->refuser($demande);
        $this->addFlash('succes', sprintf('La demande de %s est refusée et effacée. Aucun e-mail n’est envoyé.', $demande->getNom()));

        return $this->redirectToRoute('personnes', ['_fragment' => 'demandes']);
    }
}
