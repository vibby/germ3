<?php

namespace App\Controller;

use App\Entity\Trimestre;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Telephone;
use App\Whatsapp\ClientWhatsapp;
use App\Whatsapp\EnvoiRefuse;
use App\Whatsapp\Rappels;
use App\Whatsapp\ReglagesWhatsapp;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class WhatsappController extends AbstractController
{
    public function __construct(private readonly ReglagesWhatsapp $reglages)
    {
    }

    /** Aperçu des rappels d'un samedi, puis envoi à ceux qu'on a cochés. */
    #[Route('/rappels/{id}/{date}', name: 'rappels', requirements: ['id' => '\d+', 'date' => '\d{4}-\d{2}-\d{2}'], methods: ['GET', 'POST'])]
    public function rappels(Trimestre $trimestre, string $date, Request $request, Rappels $rappels, ClockInterface $horloge): Response
    {
        if (!\in_array($date, $trimestre->getSamedis(), true)) {
            throw $this->createNotFoundException();
        }
        $passe = $date < $horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d');
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('rappels', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            if ($passe || !$this->reglages->estConfigure()) {
                $this->addFlash('erreur', $passe ? 'Ce samedi est passé.' : 'WhatsApp n’est pas configuré.');

                return $this->redirectToRoute('rappels', ['id' => $trimestre->getId(), 'date' => $date]);
            }
            $derniers = $request->request->all('derniers');
            $choisis = [];
            foreach ($request->request->all('personnes') as $id) {
                $choisis[(int) $id] = (int) ($derniers[$id] ?? 0);
            }
            $resultat = $rappels->envoyer($trimestre, $date, $choisis);
            foreach ($resultat['erreurs'] as $erreur) {
                $this->addFlash('erreur', $erreur);
            }
            if ($resultat['envoyes'] > 0) {
                $this->addFlash('succes', sprintf('%d rappel(s) envoyé(s).', $resultat['envoyes']));
            } elseif ([] === $resultat['erreurs']) {
                $this->addFlash('erreur', 'Aucun rappel envoyé : personne n’est coché, ou ces rappels viennent déjà de partir.');
            }

            return $this->redirectToRoute('rappels', ['id' => $trimestre->getId(), 'date' => $date]);
        }

        return $this->render('rappels/apercu.html.twig', [
            'trimestre' => $trimestre,
            'date' => Synchroniseur::dateLisible($date),
            'rappels' => $rappels->preparer($trimestre, $date),
            'configure' => $this->reglages->estConfigure(),
            'passe' => $passe,
        ]);
    }

    #[Route('/parametres/whatsapp', name: 'parametres_whatsapp', methods: ['POST'])]
    public function enregistrer(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $id = trim((string) $request->request->get('id_numero'));
        $jeton = trim((string) $request->request->get('jeton'));
        $modele = trim((string) $request->request->get('modele'));
        $erreur = match (true) {
            !preg_match('/^\d{5,30}$/', $id) => 'L’identifiant du numéro ne contient que des chiffres. Ce n’est pas le numéro de téléphone.',
            !preg_match('/^[a-z0-9_]{1,512}$/', $modele) => 'Le nom du modèle s’écrit en minuscules, chiffres et tirets bas.',
            '' === $jeton && '' === $this->reglages->jeton() => 'Indiquez le jeton d’accès.',
            default => null,
        };
        if (null === $erreur) {
            $this->reglages->enregistrer($id, $jeton, $modele);
        }
        $this->addFlash(null === $erreur ? 'succes' : 'erreur', $erreur ?? 'Réglages WhatsApp enregistrés. Envoyez-vous un message d’essai.');

        return $this->redirectToRoute('parametres');
    }

    #[Route('/parametres/whatsapp/essai', name: 'parametres_whatsapp_essai', methods: ['POST'])]
    public function essai(Request $request, ClientWhatsapp $client): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_essai', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $numero = Telephone::normaliser((string) $request->request->get('numero'));
        try {
            if (null === $numero) {
                throw new EnvoiRefuse('Ce numéro de téléphone n’est pas valable.');
            }
            if (ReglagesWhatsapp::MODELE_DE_META === $this->reglages->modele()) {
                $client->envoyerModele($numero, ReglagesWhatsapp::MODELE_DE_META, 'en_US', []);
            } else {
                $client->envoyerModele($numero, $this->reglages->modele(), ReglagesWhatsapp::LANGUE, ['Camille', 'samedi 1 janv.', 'sonorisation (essai)']);
            }
            $this->addFlash('succes', 'Message d’essai accepté par WhatsApp. Il doit arriver dans quelques secondes.');
        } catch (EnvoiRefuse $e) {
            $this->addFlash('erreur', $e->getMessage());
        }

        return $this->redirectToRoute('parametres');
    }
}
