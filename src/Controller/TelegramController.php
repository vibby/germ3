<?php

namespace App\Controller;

use App\Entity\Person;
use App\Language\Translatable;
use App\Telegram\TelegramClient;
use App\Telegram\TelegramReceiver;
use App\Telegram\TelegramSettings;
use App\Whatsapp\SendRefused;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function Symfony\Component\Translation\t;

final class TelegramController extends AbstractController
{
    public function __construct(private readonly TelegramSettings $reglages)
    {
    }

    /**
     * Adresse publique appelée par Telegram. Sans compte : c'est le secret,
     * convenu à l'activation et renvoyé dans chaque appel, qui protège.
     */
    #[Route('/webhook/telegram', name: 'webhook_telegram', methods: ['POST'])]
    public function receive(Request $request, TelegramReceiver $reception): Response
    {
        $secret = $this->reglages->webhookSecret();
        if ('' === $secret || !hash_equals($secret, (string) $request->headers->get('X-Telegram-Bot-Api-Secret-Token'))) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }
        $notification = json_decode($request->getContent(), true);
        if (\is_array($notification)) {
            $reception->handle($notification);
        }

        // Toujours 200 : sinon Telegram renvoie la même notification.
        return new Response('', Response::HTTP_OK);
    }

    /** Le jeton de @BotFather : germ lit le nom du bot et active la réception. */
    #[Route(['fr' => '/parametres/telegram', 'en' => '/en/settings/telegram', 'de' => '/de/einstellungen/telegram', 'es' => '/es/ajustes/telegram', 'pt' => '/pt/definicoes/telegram'], name: 'settings_telegram', methods: ['POST'])]
    public function save(Request $request, TelegramClient $client): Response
    {
        if (!$this->isCsrfTokenValid('telegram', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if ($request->request->getBoolean('oublier')) {
            $this->reglages->forget();
            $this->addFlash('success', 'The Telegram bot is disconnected from germ.');

            return $this->redirectToRoute('settings', ['_fragment' => 'telegram']);
        }
        $jeton = trim((string) $request->request->get('jeton')) ?: $this->reglages->token();
        if ('' === $jeton) {
            $this->addFlash('error', 'Paste the token given by @BotFather.');

            return $this->redirectToRoute('settings', ['_fragment' => 'telegram']);
        }
        try {
            $nom = $client->botName($jeton);
            $secret = bin2hex(random_bytes(24));
            $client->enableReception($jeton, $this->generateUrl('webhook_telegram', [], UrlGeneratorInterface::ABSOLUTE_URL), $secret);
            $this->reglages->save($jeton, $nom, $secret);
            $this->addFlash('success', t('Telegram bot @%nom% linked to germ.', ['%nom%' => $nom]));
        } catch (SendRefused $e) {
            $this->addFlash('error', Translatable::of($e));
        }

        return $this->redirectToRoute('settings', ['_fragment' => 'telegram']);
    }

    /** Nouveau lien d'inscription au bot, à transmettre à la personne. */
    #[Route(['fr' => '/personnes/{id}/telegram', 'en' => '/en/people/{id}/telegram', 'de' => '/de/personen/{id}/telegram', 'es' => '/es/personas/{id}/telegram', 'pt' => '/pt/pessoas/{id}/telegram'], name: 'person_telegram', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function link(\App\Entity\Person $personne, Request $request, EntityManagerInterface $em, ClockInterface $horloge): Response
    {
        if (!$this->isCsrfTokenValid('personne_telegram', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->reglages->isConfigured()) {
            $this->addFlash('error', 'First link a Telegram bot in the settings.');
        } elseif ($request->request->getBoolean('delier')) {
            $personne->unlinkTelegram();
            $em->flush();
            $this->addFlash('success', t('Telegram is no longer linked to %nom%.', ['%nom%' => $personne->getFullName()]));
        } else {
            $jeton = $personne->createTelegramToken($horloge->now());
            $em->flush();
            $this->addFlash('info', t('Telegram link for %nom%, to pass on (valid 30 days): %lien%', ['%nom%' => $personne->getFullName(), '%lien%' => $this->reglages->startLink($jeton)]));
        }

        return $this->redirectToRoute('person_edit', ['id' => $personne->getId()]);
    }
}
