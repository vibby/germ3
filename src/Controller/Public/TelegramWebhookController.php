<?php

namespace App\Controller\Public;

use App\Telegram\TelegramReceiver;
use App\Telegram\TelegramSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Messages written to the Telegram bot. */
final class TelegramWebhookController extends AbstractController
{
    public function __construct(private readonly TelegramSettings $settings)
    {
    }

    /**
     * Public address called by Telegram. Without an account: the secret,
     * agreed on activation and sent back in each call, protects it.
     */
    #[Route('/webhook/telegram', name: 'webhook_telegram', methods: ['POST'])]
    public function receive(Request $request, TelegramReceiver $receiving): Response
    {
        $secret = $this->settings->webhookSecret();
        if ('' === $secret || !hash_equals($secret, (string) $request->headers->get('X-Telegram-Bot-Api-Secret-Token'))) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }
        $notification = json_decode($request->getContent(), true);
        if (\is_array($notification)) {
            $receiving->handle($notification);
        }

        // Always 200: otherwise Telegram sends the same notification again.
        return new Response('', Response::HTTP_OK);
    }
}
