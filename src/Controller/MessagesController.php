<?php

namespace App\Controller;

use App\Language\Phrases;
use App\Language\Translatable;
use App\Messaging\Channels\MessageChannel;
use App\Messaging\Channels\Channels;
use App\Messaging\Templates\MessageTemplate;
use App\Messaging\Templates\Templates;
use App\Whatsapp\SendRefused;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatableInterface;

use function Symfony\Component\Translation\t;

/**
 * Les textes des messages de l'assistant : un seul texte par message, publié
 * d'un coup sur chaque canal (WhatsApp, e-mail, Telegram…).
 */
final class MessagesController extends AbstractController
{
    public function __construct(
        private readonly Templates $templates,
        private readonly Channels $channels,
    ) {
    }

    #[Route(['fr' => '/parametres/messages', 'en' => '/en/settings/messages', 'de' => '/de/einstellungen/nachrichten', 'es' => '/es/ajustes/mensajes', 'pt' => '/pt/definicoes/mensagens'], name: 'settings_messages', methods: ['GET'])]
    public function list(): Response
    {
        $messages = [];
        foreach ($this->templates->all() as $code => $template) {
            $messages[] = ['template' => $template, 'text' => $this->templates->text($code), 'modified' => $this->templates->isModified($code), 'channels' => $this->channelsOf($template)];
        }

        return $this->render('settings/messages/list.html.twig', ['messages' => $messages]);
    }

    #[Route(['fr' => '/parametres/messages/{code}', 'en' => '/en/settings/messages/{code}', 'de' => '/de/einstellungen/nachrichten/{code}', 'es' => '/es/ajustes/mensajes/{code}', 'pt' => '/pt/definicoes/mensagens/{code}'], name: 'settings_message', methods: ['GET', 'POST'])]
    public function edit(string $code, Request $request): Response
    {
        $template = $this->template($code);
        $text = $this->templates->text($code);
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('message_'.$code, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $text = $request->request->has('restore') ? $template->default : str_replace("\r\n", "\n", (string) $request->request->get('text'));
            $error = $this->textError($template, $text);
            if (null === $error) {
                $this->templates->save($code, $text);
                $failures = [];
                $done = [];
                foreach ($this->channelsOf($template) as $channel) {
                    try {
                        $done[] = $channel->publish($template, $text);
                    } catch (SendRefused $e) {
                        $failures[] = t('%channel%: %error%', ['%channel%' => $channel->label(), '%error%' => Translatable::of($e)]);
                    }
                }
                $this->addFlash('success', new Phrases($request->request->has('restore') ? 'Original text restored.' : 'Text saved.', ...$done));
                foreach ($failures as $failure) {
                    $this->addFlash('error', $failure);
                }

                return $this->redirectToRoute('settings_message', ['code' => $code]);
            }
        }

        return $this->render('settings/messages/edit.html.twig', [
            'template' => $template,
            'text' => $text,
            'modified' => $text !== $template->default,
            'channels' => $this->channelsOf($template),
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** Morceau de page chargé après coup : Meta peut être lent à répondre. */
    #[Route(['fr' => '/parametres/messages/{code}/etat/{channel}', 'en' => '/en/settings/messages/{code}/status/{channel}', 'de' => '/de/einstellungen/nachrichten/{code}/status/{channel}', 'es' => '/es/ajustes/mensajes/{code}/estado/{channel}', 'pt' => '/pt/definicoes/mensagens/{code}/estado/{channel}'], name: 'settings_message_status', methods: ['GET'])]
    public function status(string $code, string $channel): Response
    {
        $template = $this->template($code);

        return $this->render('settings/messages/_status.html.twig', [
            'template' => $template,
            'channel' => $this->channelOf($template, $channel),
            'state' => $this->channelOf($template, $channel)->status($template, $this->templates->text($code)),
        ]);
    }

    /** Publie de nouveau le texte enregistré sur un canal (une soumission à Meta refusée ou remise à plus tard). */
    #[Route(['fr' => '/parametres/messages/{code}/publier/{channel}', 'en' => '/en/settings/messages/{code}/publish/{channel}', 'de' => '/de/einstellungen/nachrichten/{code}/veroeffentlichen/{channel}', 'es' => '/es/ajustes/mensajes/{code}/publicar/{channel}', 'pt' => '/pt/definicoes/mensagens/{code}/publicar/{channel}'], name: 'settings_message_publish', methods: ['POST'])]
    public function publish(string $code, string $channel, Request $request): Response
    {
        $template = $this->template($code);
        $theChannel = $this->channelOf($template, $channel);
        if (!$this->isCsrfTokenValid('message_'.$code, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $text = $this->templates->text($code);
        $error = Templates::textError($template, $text) ?? $theChannel->textError($template, $text);
        try {
            if (null !== $error) {
                throw SendRefused::translatable('%error%', ['%error%' => \is_string($error) ? t($error) : $error]);
            }
            $this->addFlash('success', $theChannel->publish($template, $text));
        } catch (SendRefused $e) {
            $this->addFlash('error', t('%channel%: %error%', ['%channel%' => $theChannel->label(), '%error%' => Translatable::of($e)]));
        }

        return $this->redirectToRoute('settings_message', ['code' => $code]);
    }

    /** Les anciennes pages, sous WhatsApp. */
    #[Route(['fr' => '/parametres/whatsapp/modele', 'en' => '/en/settings/whatsapp/template', 'de' => '/de/einstellungen/whatsapp/vorlage', 'es' => '/es/ajustes/whatsapp/plantilla', 'pt' => '/pt/definicoes/whatsapp/modelo'], name: 'legacy_whatsapp_template', methods: ['GET'])]
    #[Route(['fr' => '/parametres/whatsapp/modeles/{code}', 'en' => '/en/settings/whatsapp/templates/{code}', 'de' => '/de/einstellungen/whatsapp/vorlagen/{code}', 'es' => '/es/ajustes/whatsapp/plantillas/{code}', 'pt' => '/pt/definicoes/whatsapp/modelos/{code}'], name: 'legacy_whatsapp_fixed_template', methods: ['GET'])]
    public function oldPage(string $code = 'rappel'): Response
    {
        return $this->redirectToRoute('settings_message', ['code' => $this->template($code)->code], Response::HTTP_MOVED_PERMANENTLY);
    }

    private function template(string $code): MessageTemplate
    {
        if (!$this->templates->exists($code)) {
            throw $this->createNotFoundException();
        }

        return $this->templates->template($code);
    }

    /** @return array<string, MessageChannel> */
    private function channelsOf(MessageTemplate $template): array
    {
        return array_filter($this->channels->all(), static fn (MessageChannel $c) => $template->isSentBy($c->code()));
    }

    private function channelOf(MessageTemplate $template, string $code): MessageChannel
    {
        return $this->channelsOf($template)[$code] ?? throw $this->createNotFoundException();
    }

    private function textError(MessageTemplate $template, string $text): string|TranslatableInterface|null
    {
        $error = Templates::textError($template, $text);
        foreach ($this->channelsOf($template) as $channel) {
            $error ??= $channel->textError($template, $text);
        }

        return $error;
    }
}
