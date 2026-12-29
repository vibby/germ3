<?php

namespace App\Controller;

use App\Whatsapp\ClientWhatsapp;
use App\Whatsapp\EnvoiRefuse;
use App\Whatsapp\Rappels;
use App\Whatsapp\ReglagesWhatsapp;
use App\Whatsapp\Remplacements;
use App\Planning\Cycle\EnvoiDesLiens;
use App\Planning\Cycle\EnvoiDesSabbats;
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
    #[Route('/parametres/whatsapp/etat/{code}', name: 'whatsapp_modele_etat', methods: ['GET'], defaults: ['code' => 'rappel'])]
    public function etat(string $code, ReglagesWhatsapp $reglages, ClientWhatsapp $client): Response
    {
        if (!$reglages->peutGererModele()) {
            throw $this->createNotFoundException();
        }
        $nom = match ($code) {
            'rappel' => $reglages->modele(),
            'disponibilites' => EnvoiDesLiens::MODELE,
            'services' => EnvoiDesSabbats::MODELE,
            'remplacement' => Remplacements::MODELE,
            default => throw $this->createNotFoundException(),
        };
        $modele = $erreur = null;
        try {
            $modele = $client->lireModele($nom, ReglagesWhatsapp::LANGUE);
        } catch (EnvoiRefuse $e) {
            $erreur = $e->getMessage();
        }

        return $this->render('parametres/_etat_modele.html.twig', ['nom' => $nom, 'modele' => $modele, 'erreur' => $erreur, 'rappel' => 'rappel' === $code]);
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
                // Un texte identique se soumet encore si les boutons ont changé dans germ.
                $texte === $modele?->texte && \in_array($modele->boutons, [null, self::BOUTONS], true) => 'Le texte n’a pas changé.',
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
            'boutons_a_jour' => null === $modele?->boutons || self::BOUTONS === $modele->boutons,
            'texte_max' => Rappels::TEXTE_MAX,
        ], new Response(status: $envoi ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * Les modèles au texte fixe, à faire approuver par Meta.
     *
     * @return array{nom: string, titre: string, explication: string, texte: string, exemple: list<string>, boutons: list<string>, lien: ?array{texte: string, adresse: string, exemple: string}}
     */
    private function modeleFixe(string $code, EnvoiDesLiens $liens): array
    {
        return match ($code) {
            'remplacement' => [
                'nom' => Remplacements::MODELE,
                'titre' => 'Message de demande de remplacement',
                'explication' => 'Quand quelqu’un se désiste, ce message part vers toutes les personnes de son lieu qui ont le rôle, sont disponibles cette semaine et n’y sont pas déjà de service. La première qui répond « '.Remplacements::BOUTON_OUI.' » prend la place, dans germ et dans le Google Sheet ; les autres sont remerciées. Sans volontaire après 48 heures, ou la veille au soir, le responsable est prévenu.',
                'texte' => Remplacements::TEXTE,
                'exemple' => Remplacements::EXEMPLE,
                'boutons' => [Remplacements::BOUTON_OUI, Remplacements::BOUTON_NON],
                'lien' => null,
            ],
            'disponibilites' => [
                'nom' => EnvoiDesLiens::MODELE,
                'titre' => 'Message du lien des disponibilités',
                'explication' => 'Un mois avant chaque trimestre, ce message part vers chaque personne au planning qui a accepté WhatsApp, avec un bouton vers sa page personnelle de disponibilités.',
                'texte' => EnvoiDesLiens::TEXTE,
                'exemple' => EnvoiDesLiens::EXEMPLE,
                'boutons' => [],
                'lien' => $liens->bouton(),
            ],
            'services' => [
                'nom' => EnvoiDesSabbats::MODELE,
                'titre' => 'Message des services du trimestre',
                'explication' => 'Quinze jours avant chaque trimestre, juste après le remplissage du planning, ce message part vers chaque personne placée, avec la liste de ses services. « '.EnvoiDesSabbats::BOUTON_OUI.' » confirme toutes ses places ; le bouton lien ouvre ses disponibilités : un samedi où elle n’est plus disponible est proposé aux personnes disponibles.',
                'texte' => EnvoiDesSabbats::TEXTE,
                'exemple' => EnvoiDesSabbats::EXEMPLE,
                'boutons' => [EnvoiDesSabbats::BOUTON_OUI],
                'lien' => $liens->bouton(),
            ],
            default => throw $this->createNotFoundException(),
        };
    }

    #[Route('/parametres/whatsapp/modeles/{code}', name: 'whatsapp_modele_fixe', methods: ['GET', 'POST'])]
    public function modeleFixeAApprouver(string $code, Request $request, ReglagesWhatsapp $reglages, ClientWhatsapp $client, EnvoiDesLiens $liens): Response
    {
        $definition = $this->modeleFixe($code, $liens);
        $modele = $erreur = null;
        $lu = false;
        if ($reglages->peutGererModele()) {
            try {
                $modele = $client->lireModele($definition['nom'], ReglagesWhatsapp::LANGUE);
                $lu = true;
            } catch (EnvoiRefuse $e) {
                $erreur = $e->getMessage();
            }
        }
        $soumettable = $lu && (null === $modele || ($modele->estModifiable() && 'APPROVED' !== $modele->statut));

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('whatsapp_modele_fixe', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $erreur ??= $soumettable ? null : 'Ce modèle ne peut pas être soumis pour le moment.';
            if (null === $erreur) {
                try {
                    $client->soumettreModele($modele?->id, $definition['nom'], ReglagesWhatsapp::LANGUE, $definition['texte'], $definition['exemple'], $definition['boutons'], $definition['lien']);
                    $this->addFlash('succes', 'Modèle soumis à Meta. Les messages partiront dès qu’il sera approuvé.');

                    return $this->redirectToRoute('whatsapp_modele_fixe', ['code' => $code]);
                } catch (EnvoiRefuse $e) {
                    $erreur = $e->getMessage();
                }
            }
        }

        return $this->render('parametres/modele_fixe.html.twig', $definition + [
            'configure' => $reglages->peutGererModele(),
            'modele' => $modele,
            'lu' => $lu,
            'soumettable' => $soumettable,
            'erreur' => $erreur,
        ], new Response(status: null !== $erreur && $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
