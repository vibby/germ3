<?php

namespace App\Controller;

use App\Command\HourlyTask;
use App\Privacy\ContactDetails;
use App\Google\GoogleAuthorization;
use App\Planning\Sync\KnownNotes;
use App\Planning\Quarter\Departments;
use App\Planning\Quarter\BlankTemplate;
use App\Whatsapp\WhatsappSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class SettingsController extends AbstractController
{
    #[Route(['fr' => '/parametres', 'en' => '/en/settings', 'de' => '/de/einstellungen', 'es' => '/es/ajustes', 'pt' => '/pt/definicoes'], name: 'settings', methods: ['GET'])]
    public function index(\App\Repository\DepartmentRepository $listeDepartements, GoogleAuthorization $google, Departments $departements, WhatsappSettings $whatsapp, ContactDetails $coordonnees, HourlyTask $tache, KnownNotes $notes, \App\Telegram\TelegramSettings $telegram, #[Autowire('%env(bool:GERM_OUTILS_DEV)%')] bool $outilsDev): Response
    {
        return $this->render('parametres/index.html.twig', [
            'google_client_id' => $google->clientId(),
            'google_a_un_secret' => $google->hasSecret(),
            'google_cle_api' => $google->apiKey(),
            'google_retour' => $this->generateUrl('google_callback', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'google_configure' => $google->isConfigured(),
            'google_connecte' => $google->isConnected(),
            'outils_dev' => $outilsDev,
            'tache' => $tache->lastRun(),
            'whatsapp' => $whatsapp,
            'whatsapp_a_un_jeton' => '' !== $whatsapp->token(),
            'whatsapp_a_un_secret' => '' !== $whatsapp->appSecret(),
            'whatsapp_webhook' => $this->generateUrl('webhook_whatsapp', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'coordonnees' => $coordonnees,
            'coordonnees_max' => ContactDetails::MAX_LENGTH,
            'lignes' => BlankTemplate::rows(),
            'departements' => $departements->byRow(),
            'departement_max' => Departments::MAX_LENGTH,
            'noms_departements' => array_map(static fn ($d) => mb_strtoupper($d->getName()), $listeDepartements->enOrdre()),
            'notes' => $notes->all(),
            'telegram' => $telegram,
        ]);
    }

    #[Route(['fr' => '/parametres/departements', 'en' => '/en/settings/departments', 'de' => '/de/einstellungen/abteilungen', 'es' => '/es/ajustes/departamentos', 'pt' => '/pt/definicoes/departamentos'], name: 'settings_departments', methods: ['POST'])]
    public function departments(Request $request, Departments $departements): Response
    {
        if (!$this->isCsrfTokenValid('departements', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $departements->save($request->request->all('departements'));
        $this->addFlash('succes', 'Departments saved. They will be written into the next blank Google Sheets.');

        return $this->redirectToRoute('settings');
    }

    #[Route(['fr' => '/parametres/textes', 'en' => '/en/settings/texts', 'de' => '/de/einstellungen/texte', 'es' => '/es/ajustes/textos', 'pt' => '/pt/definicoes/textos'], name: 'settings_texts', methods: ['POST'])]
    public function texts(Request $request, KnownNotes $notes): Response
    {
        if (!$this->isCsrfTokenValid('textes', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $notes->replace(explode("\n", (string) $request->request->get('textes')));
        $this->addFlash('succes', 'Texts saved. They count from the next change of their cell in the Google Sheet.');

        return $this->redirectToRoute('settings', ['_fragment' => 'textes']);
    }
}
