<?php

namespace App\Controller;

use App\Privacy\ContactDetails;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PrivacyController extends AbstractController
{
    public function __construct(private readonly ContactDetails $coordonnees)
    {
    }

    /** Page publique, demandée par Meta. Absente tant qu'on ne sait pas qui répond des données. */
    #[Route(['fr' => '/confidentialite', 'en' => '/en/privacy', 'de' => '/de/datenschutz', 'es' => '/es/privacidad', 'pt' => '/pt/privacidade'], name: 'privacy', methods: ['GET'])]
    public function page(): Response
    {
        if (!$this->coordonnees->isComplete()) {
            throw $this->createNotFoundException();
        }

        return $this->render('confidentialite/page.html.twig', ['coordonnees' => $this->coordonnees]);
    }

    /** Mentions légales (éditeur, directeur de la publication, hébergeur). Absentes tant qu'elles ne sont pas toutes saisies. */
    #[Route(['fr' => '/mentions-legales', 'en' => '/en/legal-notice', 'de' => '/de/impressum', 'es' => '/es/aviso-legal', 'pt' => '/pt/aviso-legal'], name: 'legal_notice', methods: ['GET'])]
    public function legalNotice(): Response
    {
        if (!$this->coordonnees->legalNoticeComplete()) {
            throw $this->createNotFoundException();
        }

        return $this->render('confidentialite/mentions_legales.html.twig', ['coordonnees' => $this->coordonnees]);
    }

    #[Route(['fr' => '/parametres/mentions-legales', 'en' => '/en/settings/legal-notice', 'de' => '/de/einstellungen/impressum', 'es' => '/es/ajustes/aviso-legal', 'pt' => '/pt/definicoes/aviso-legal'], name: 'settings_legal_notice', methods: ['POST'])]
    public function saveLegalNotice(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('mentions_legales', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $erreur = $this->coordonnees->saveLegalNotice(...array_map(
            static fn (string $champ) => trim((string) $request->request->get($champ)),
            ['directeur', 'hebergeur', 'hebergeur_adresse', 'hebergeur_telephone'],
        ));
        $succes = $this->coordonnees->legalNoticeComplete()
            ? 'Legal notice saved. The page is online.'
            : 'Legal notice saved. The page will go online once the responsible organisation\'s details are entered.';
        $this->addFlash(null === $erreur ? 'succes' : 'erreur', $erreur ?? $succes);

        return $this->redirectToRoute('settings', ['_fragment' => 'confidentialite']);
    }

    #[Route(['fr' => '/parametres/confidentialite', 'en' => '/en/settings/privacy', 'de' => '/de/einstellungen/datenschutz', 'es' => '/es/ajustes/privacidad', 'pt' => '/pt/definicoes/privacidade'], name: 'settings_privacy', methods: ['POST'])]
    public function save(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('confidentialite', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $erreur = $this->coordonnees->save(...array_map(
            static fn (string $champ) => trim((string) $request->request->get($champ)),
            ['responsable', 'email', 'adresse'],
        ));
        $this->addFlash(null === $erreur ? 'succes' : 'erreur', $erreur ?? 'Contact details saved. The privacy policy is online.');

        return $this->redirectToRoute('settings');
    }
}
