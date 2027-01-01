<?php

namespace App\Controller\Public;

use App\Whatsapp\Receiver;
use App\Whatsapp\WhatsappSettings;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public address called by Meta. Without an account: the verification token,
 * then each notification's signature, protect it.
 */
#[Route('/webhook/whatsapp')]
final class WhatsappWebhookController
{
    public function __construct(private readonly WhatsappSettings $settings)
    {
    }

    /** Meta checks the address when it is registered: its challenge is sent back. */
    #[Route('', name: 'webhook_whatsapp', methods: ['GET'])]
    public function verify(Request $request): Response
    {
        // PHP replaces the dots of parameters (hub.mode…) with underscores.
        $expected = $this->settings->verifyToken();
        if ('' === $expected
            || 'subscribe' !== $request->query->getString('hub_mode')
            || !hash_equals($expected, $request->query->getString('hub_verify_token'))) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        return new Response($request->query->getString('hub_challenge'), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[Route('', name: 'webhook_whatsapp_receive', methods: ['POST'])]
    public function receive(Request $request, Receiver $receiving): Response
    {
        $body = $request->getContent();
        $secret = $this->settings->appSecret();
        $signature = (string) $request->headers->get('X-Hub-Signature-256');
        if ('' === $secret || !hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $signature)) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        $notification = json_decode($body, true);
        if (\is_array($notification)) {
            try {
                $receiving->record($notification);
            } catch (UniqueConstraintViolationException) {
                // The same message arrives twice at the same time: Meta will try again.
                return new Response('', Response::HTTP_SERVICE_UNAVAILABLE);
            }
        }

        return new Response();
    }
}
