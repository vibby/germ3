<?php

namespace App\Controller\Public;

use App\Privacy\ContactDetails;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** The privacy policy and the legal notice. */
final class PrivacyController extends AbstractController
{
    public function __construct(private readonly ContactDetails $coordinates)
    {
    }

    /** Public page, required by Meta. Missing as long as it is not known who is responsible for the data. */
    #[Route(['fr' => '/fr/confidentialite', 'en' => '/en/privacy', 'de' => '/de/datenschutz', 'es' => '/es/privacidad', 'pt' => '/pt/privacidade'], name: 'privacy', methods: ['GET'])]
    public function page(): Response
    {
        if (!$this->coordinates->isComplete()) {
            throw $this->createNotFoundException();
        }

        return $this->render('privacy/page.html.twig', ['contact' => $this->coordinates]);
    }

    /** Legal notice (publisher, publication director, host). Missing as long as it is not all entered. */
    #[Route(['fr' => '/fr/mentions-legales', 'en' => '/en/legal-notice', 'de' => '/de/impressum', 'es' => '/es/aviso-legal', 'pt' => '/pt/aviso-legal'], name: 'legal_notice', methods: ['GET'])]
    public function legalNotice(): Response
    {
        if (!$this->coordinates->legalNoticeComplete()) {
            throw $this->createNotFoundException();
        }

        return $this->render('privacy/legal_notice.html.twig', ['contact' => $this->coordinates]);
    }
}
