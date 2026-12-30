<?php

namespace App\Controller;

use App\Command\TacheHoraire;
use App\Confidentialite\Coordonnees;
use App\Google\AutorisationGoogle;
use App\Planning\Synchronisation\NotesConnues;
use App\Planning\Trimestre\Departements;
use App\Planning\Trimestre\ModeleVierge;
use App\Whatsapp\ReglagesWhatsapp;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class ParametresController extends AbstractController
{
    #[Route('/parametres', name: 'parametres', methods: ['GET'])]
    public function index(\App\Repository\DepartementRepository $listeDepartements, AutorisationGoogle $google, Departements $departements, ReglagesWhatsapp $whatsapp, Coordonnees $coordonnees, TacheHoraire $tache, NotesConnues $notes, \App\Telegram\ReglagesTelegram $telegram, #[Autowire('%env(bool:GERM_OUTILS_DEV)%')] bool $outilsDev): Response
    {
        return $this->render('parametres/index.html.twig', [
            'google_client_id' => $google->clientId(),
            'google_a_un_secret' => $google->aUnSecret(),
            'google_cle_api' => $google->cleApi(),
            'google_retour' => $this->generateUrl('google_retour', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'google_configure' => $google->estConfiguree(),
            'google_connecte' => $google->estConnectee(),
            'outils_dev' => $outilsDev,
            'tache' => $tache->dernierPassage(),
            'whatsapp' => $whatsapp,
            'whatsapp_a_un_jeton' => '' !== $whatsapp->jeton(),
            'whatsapp_a_un_secret' => '' !== $whatsapp->secretApplication(),
            'whatsapp_webhook' => $this->generateUrl('webhook_whatsapp', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'coordonnees' => $coordonnees,
            'coordonnees_max' => Coordonnees::LONGUEUR_MAX,
            'lignes' => ModeleVierge::lignes(),
            'departements' => $departements->parLigne(),
            'departement_max' => Departements::LONGUEUR_MAX,
            'noms_departements' => array_map(static fn ($d) => mb_strtoupper($d->getNom()), $listeDepartements->enOrdre()),
            'notes' => $notes->liste(),
            'telegram' => $telegram,
        ]);
    }

    #[Route('/parametres/departements', name: 'parametres_departements', methods: ['POST'])]
    public function departements(Request $request, Departements $departements): Response
    {
        if (!$this->isCsrfTokenValid('departements', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $departements->enregistrer($request->request->all('departements'));
        $this->addFlash('succes', 'Départements enregistrés. Ils seront écrits dans les prochains Google Sheets vierges.');

        return $this->redirectToRoute('parametres');
    }

    #[Route('/parametres/textes', name: 'parametres_textes', methods: ['POST'])]
    public function textes(Request $request, NotesConnues $notes): Response
    {
        if (!$this->isCsrfTokenValid('textes', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $notes->remplacer(explode("\n", (string) $request->request->get('textes')));
        $this->addFlash('succes', 'Textes enregistrés. Ils comptent à partir de la prochaine modification de leur case dans le Google Sheet.');

        return $this->redirectToRoute('parametres', ['_fragment' => 'textes']);
    }
}
