<?php

namespace App\Controller;

use App\Whatsapp\Reception;
use App\Whatsapp\ReglagesWhatsapp;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Adresse publique appelée par Meta. Sans compte : c'est le jeton de
 * vérification, puis la signature de chaque notification, qui protègent.
 */
#[Route('/webhook/whatsapp')]
final class WebhookWhatsappController
{
    public function __construct(private readonly ReglagesWhatsapp $reglages)
    {
    }

    /** Meta vérifie l'adresse quand on l'enregistre : on lui renvoie son défi. */
    #[Route('', name: 'webhook_whatsapp', methods: ['GET'])]
    public function verifier(Request $request): Response
    {
        // PHP remplace les points des paramètres (hub.mode…) par des tirets bas.
        $attendu = $this->reglages->jetonVerification();
        if ('' === $attendu
            || 'subscribe' !== $request->query->getString('hub_mode')
            || !hash_equals($attendu, $request->query->getString('hub_verify_token'))) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        return new Response($request->query->getString('hub_challenge'), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[Route('', name: 'webhook_whatsapp_recevoir', methods: ['POST'])]
    public function recevoir(Request $request, Reception $reception): Response
    {
        $corps = $request->getContent();
        $secret = $this->reglages->secretApplication();
        $signature = (string) $request->headers->get('X-Hub-Signature-256');
        if ('' === $secret || !hash_equals('sha256='.hash_hmac('sha256', $corps, $secret), $signature)) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        $notification = json_decode($corps, true);
        if (\is_array($notification)) {
            try {
                $reception->enregistrer($notification);
            } catch (UniqueConstraintViolationException) {
                // Le même message arrive deux fois en même temps : Meta réessaiera.
                return new Response('', Response::HTTP_SERVICE_UNAVAILABLE);
            }
        }

        return new Response();
    }
}
