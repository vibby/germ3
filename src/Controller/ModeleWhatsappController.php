<?php

namespace App\Controller;

use App\Whatsapp\ClientWhatsapp;
use App\Whatsapp\EnvoiRefuse;
use App\Whatsapp\Rappels;
use App\Whatsapp\ReglagesWhatsapp;
use App\Whatsapp\Remplacements;
use App\Whatsapp\Reponses;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Modifie le texte du rappel et le soumet à Meta. */
final class ModeleWhatsappController extends AbstractController
{
    private const BOUTONS = [Reponses::BOUTON_OUI, Reponses::BOUTON_NON];

    /** Morceau de page, chargé après les paramètres : Meta peut être lent à répondre. */
    #[Route('/parametres/whatsapp/etat', name: 'whatsapp_modele_etat', methods: ['GET'])]
    public function etat(ReglagesWhatsapp $reglages, ClientWhatsapp $client): Response
    {
        if (!$reglages->peutGererModele()) {
            throw $this->createNotFoundException();
        }
        $modele = $erreur = null;
        try {
            $modele = $client->lireModele($reglages->modele(), ReglagesWhatsapp::LANGUE);
        } catch (EnvoiRefuse $e) {
            $erreur = $e->getMessage();
        }

        return $this->render('parametres/_etat_modele.html.twig', ['nom' => $reglages->modele(), 'modele' => $modele, 'erreur' => $erreur]);
    }

    #[Route('/parametres/whatsapp/modele', name: 'whatsapp_modele', methods: ['GET', 'POST'])]
    public function modele(Request $request, ReglagesWhatsapp $reglages, ClientWhatsapp $client): Response
    {
        $envoi = $request->isMethod('POST');
        if ($envoi && !$this->isCsrfTokenValid('whatsapp_modele', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $modele = $erreur = null;
        $lu = false;
        if ($reglages->peutGererModele()) {
            try {
                $modele = $client->lireModele($reglages->modele(), ReglagesWhatsapp::LANGUE);
                $lu = true;
                // Le texte a pu être changé directement dans WhatsApp Manager.
                if (null !== $modele && null === Rappels::erreurDeTexte($modele->texte)) {
                    $reglages->enregistrerTexte($modele->texte);
                }
            } catch (EnvoiRefuse $e) {
                $erreur = $e->getMessage();
            }
        }
        $modifiable = $lu && (null === $modele || $modele->estModifiable());
        $texte = $modele?->texte ?: $reglages->texte();

        if ($envoi) {
            $texte = trim(str_replace(["\r\n", "\r"], "\n", (string) $request->request->get('texte')));
            $erreur ??= match (true) {
                !$modifiable => 'Ce modèle ne peut pas être modifié pour le moment.',
                $texte === $modele?->texte => 'Le texte n’a pas changé.',
                default => Rappels::erreurDeTexte($texte),
            };
            if (null === $erreur) {
                try {
                    $client->soumettreModele($modele?->id, $reglages->modele(), ReglagesWhatsapp::LANGUE, $texte, Rappels::EXEMPLE, self::BOUTONS);
                    $reglages->enregistrerTexte($texte);
                    $this->addFlash('succes', 'Texte soumis à Meta. Les rappels l’utiliseront dès qu’il sera approuvé.');

                    return $this->redirectToRoute('whatsapp_modele');
                } catch (EnvoiRefuse $e) {
                    $erreur = $e->getMessage();
                }
            }
        }

        return $this->render('parametres/modele.html.twig', [
            'configure' => $reglages->peutGererModele(),
            'nom' => $reglages->modele(),
            'modele' => $modele,
            'lu' => $lu,
            'modifiable' => $modifiable,
            'texte' => $texte,
            'erreur' => $erreur,
            'exemple' => Rappels::EXEMPLE,
            'boutons' => self::BOUTONS,
            'texte_max' => Rappels::TEXTE_MAX,
        ], new Response(status: $envoi ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /** Le modèle des demandes de remplacement : texte fixe, à faire approuver par Meta. */
    #[Route('/parametres/whatsapp/remplacement', name: 'whatsapp_modele_remplacement', methods: ['GET', 'POST'])]
    public function remplacement(Request $request, ReglagesWhatsapp $reglages, ClientWhatsapp $client): Response
    {
        $modele = $erreur = null;
        $lu = false;
        if ($reglages->peutGererModele()) {
            try {
                $modele = $client->lireModele(Remplacements::MODELE, ReglagesWhatsapp::LANGUE);
                $lu = true;
            } catch (EnvoiRefuse $e) {
                $erreur = $e->getMessage();
            }
        }
        $soumettable = $lu && (null === $modele || ($modele->estModifiable() && 'APPROVED' !== $modele->statut));

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('whatsapp_remplacement', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $erreur ??= $soumettable ? null : 'Ce modèle ne peut pas être soumis pour le moment.';
            if (null === $erreur) {
                try {
                    $client->soumettreModele($modele?->id, Remplacements::MODELE, ReglagesWhatsapp::LANGUE, Remplacements::TEXTE, Remplacements::EXEMPLE, [Remplacements::BOUTON_OUI, Remplacements::BOUTON_NON]);
                    $this->addFlash('succes', 'Modèle soumis à Meta. Les demandes de remplacement partiront dès qu’il sera approuvé.');

                    return $this->redirectToRoute('whatsapp_modele_remplacement');
                } catch (EnvoiRefuse $e) {
                    $erreur = $e->getMessage();
                }
            }
        }

        return $this->render('parametres/modele_remplacement.html.twig', [
            'configure' => $reglages->peutGererModele(),
            'nom' => Remplacements::MODELE,
            'texte' => Remplacements::TEXTE,
            'boutons' => [Remplacements::BOUTON_OUI, Remplacements::BOUTON_NON],
            'modele' => $modele,
            'lu' => $lu,
            'soumettable' => $soumettable,
            'erreur' => $erreur,
        ], new Response(status: null !== $erreur && $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
