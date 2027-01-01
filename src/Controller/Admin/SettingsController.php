<?php

namespace App\Controller\Admin;

use App\Command\HourlyTask;
use App\Google\GoogleAuthorization;
use App\Planning\Quarter\BlankTemplate;
use App\Planning\Quarter\Departments;
use App\Planning\Sync\KnownNotes;
use App\Privacy\ContactDetails;
use App\Support\Values;
use App\Whatsapp\WhatsappSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class SettingsController extends AbstractController
{
    #[Route(['fr' => '/fr/parametres', 'en' => '/en/settings', 'de' => '/de/einstellungen', 'es' => '/es/ajustes', 'pt' => '/pt/definicoes'], name: 'settings', methods: ['GET'])]
    public function index(\App\Repository\DepartmentRepository $departmentList, GoogleAuthorization $google, Departments $departments, WhatsappSettings $whatsapp, ContactDetails $coordinates, HourlyTask $task, KnownNotes $notes, \App\Telegram\TelegramSettings $telegram, #[Autowire('%env(bool:GERM_OUTILS_DEV)%')] bool $devTools): Response
    {
        return $this->render('settings/index.html.twig', [
            'google_client_id' => $google->clientId(),
            'google_has_secret' => $google->hasSecret(),
            'google_api_key' => $google->apiKey(),
            'google_callback' => $this->generateUrl('google_callback', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'google_configured' => $google->isConfigured(),
            'google_connected' => $google->isConnected(),
            'dev_tools' => $devTools,
            'task' => $task->lastRun(),
            'whatsapp' => $whatsapp,
            'whatsapp_has_token' => '' !== $whatsapp->token(),
            'whatsapp_has_secret' => '' !== $whatsapp->appSecret(),
            'whatsapp_webhook' => $this->generateUrl('webhook_whatsapp', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'contact' => $coordinates,
            'contact_max' => ContactDetails::MAX_LENGTH,
            'rows' => BlankTemplate::rows(),
            'departments' => $departments->byRow(),
            'department_max' => Departments::MAX_LENGTH,
            'department_names' => array_map(static fn ($d) => mb_strtoupper($d->getName()), $departmentList->inOrder()),
            'notes' => $notes->all(),
            'telegram' => $telegram,
        ]);
    }

    #[Route(['fr' => '/fr/parametres/departements', 'en' => '/en/settings/departments', 'de' => '/de/einstellungen/abteilungen', 'es' => '/es/ajustes/departamentos', 'pt' => '/pt/definicoes/departamentos'], name: 'settings_departments', methods: ['POST'])]
    public function departments(Request $request, Departments $departments): Response
    {
        if (!$this->isCsrfTokenValid('departments', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $departments->save(Values::map($request->request->all(), 'departments'));
        $this->addFlash('success', 'Departments saved. They will be written into the next blank Google Sheets.');

        return $this->redirectToRoute('settings');
    }

    #[Route(['fr' => '/fr/parametres/textes', 'en' => '/en/settings/texts', 'de' => '/de/einstellungen/texte', 'es' => '/es/ajustes/textos', 'pt' => '/pt/definicoes/textos'], name: 'settings_texts', methods: ['POST'])]
    public function texts(Request $request, KnownNotes $notes): Response
    {
        if (!$this->isCsrfTokenValid('texts', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $notes->replace(explode("\n", (string) $request->request->get('texts')));
        $this->addFlash('success', 'Texts saved. They count from the next change of their cell in the Google Sheet.');

        return $this->redirectToRoute('settings', ['_fragment' => 'texts']);
    }
}
