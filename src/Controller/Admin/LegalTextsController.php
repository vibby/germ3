<?php

namespace App\Controller\Admin;

use App\Privacy\ContactDetails;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Editing the legal notice and the privacy policy (Settings). */
final class LegalTextsController extends AbstractController
{
    public function __construct(private readonly ContactDetails $coordinates)
    {
    }

    #[Route(['fr' => '/fr/parametres/mentions-legales', 'en' => '/en/settings/legal-notice', 'de' => '/de/einstellungen/impressum', 'es' => '/es/ajustes/aviso-legal', 'pt' => '/pt/definicoes/aviso-legal'], name: 'settings_legal_notice', methods: ['POST'])]
    public function saveLegalNotice(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('legal_notice', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $error = $this->coordinates->saveLegalNotice(...array_map(
            static fn (string $field) => trim((string) $request->request->get($field)),
            ['director', 'host', 'host_address', 'host_phone'],
        ));
        $success = $this->coordinates->legalNoticeComplete()
            ? 'Legal notice saved. The page is online.'
            : 'Legal notice saved. The page will go online once the responsible organisation\'s details are entered.';
        $this->addFlash(null === $error ? 'success' : 'error', $error ?? $success);

        return $this->redirectToRoute('settings', ['_fragment' => 'privacy']);
    }

    #[Route(['fr' => '/fr/parametres/confidentialite', 'en' => '/en/settings/privacy', 'de' => '/de/einstellungen/datenschutz', 'es' => '/es/ajustes/privacidad', 'pt' => '/pt/definicoes/privacidade'], name: 'settings_privacy', methods: ['POST'])]
    public function save(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('privacy', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $error = $this->coordinates->save(...array_map(
            static fn (string $field) => trim((string) $request->request->get($field)),
            ['coordinator', 'email', 'address'],
        ));
        $this->addFlash(null === $error ? 'success' : 'error', $error ?? 'Contact details saved. The privacy policy is online.');

        return $this->redirectToRoute('settings');
    }
}
