<?php

namespace App\Controller;

use App\Language\Languages;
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
 * The texts of the assistant's messages: a text per message and per language,
 * published at once on each channel (WhatsApp, e-mail, Telegram…). The page
 * edits one language at a time (?language=…, French by default).
 */
final class MessagesController extends AbstractController
{
    public function __construct(
        private readonly Templates $templates,
        private readonly Channels $channels,
    ) {
    }

    #[Route(['fr' => '/parametres/messages', 'en' => '/en/settings/messages', 'de' => '/de/einstellungen/nachrichten', 'es' => '/es/ajustes/mensajes', 'pt' => '/pt/definicoes/mensagens'], name: 'settings_messages', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $messages = [];
        foreach ($this->templates->all() as $code => $template) {
            $modified = array_values(array_filter(Templates::languages(), fn (string $l) => $this->templates->isModified($code, $l)));
            $messages[] = ['template' => $template, 'text' => $this->templates->text($code), 'modified' => array_map(static fn (string $l) => \Locale::getDisplayLanguage($l, $request->getLocale()), $modified), 'channels' => $this->channelsOf($template)];
        }

        return $this->render('settings/messages/list.html.twig', ['messages' => $messages]);
    }

    #[Route(['fr' => '/parametres/messages/{code}', 'en' => '/en/settings/messages/{code}', 'de' => '/de/einstellungen/nachrichten/{code}', 'es' => '/es/ajustes/mensajes/{code}', 'pt' => '/pt/definicoes/mensagens/{code}'], name: 'settings_message', methods: ['GET', 'POST'])]
    public function edit(string $code, Request $request): Response
    {
        $language = self::language($request);
        $template = $this->template($code, $language);
        $text = $this->templates->text($code, $language);
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('message_'.$code, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $text = $request->request->has('restore') ? $template->default : str_replace("\r\n", "\n", (string) $request->request->get('text'));
            $error = $this->textError($template, $text);
            if (null === $error) {
                $this->templates->save($code, $text, $language);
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

                return $this->redirectToRoute('settings_message', ['code' => $code, ...self::query($language)]);
            }
        }

        $languages = [];
        foreach (Templates::languages() as $l) {
            // The tab in the language itself; in a sentence, in the page's language (« Texte en allemand »).
            $languages[$l] = ['name' => Languages::NAMES[$l], 'inPage' => \Locale::getDisplayLanguage($l, $request->getLocale()), 'modified' => $this->templates->isModified($code, $l)];
        }

        return $this->render('settings/messages/edit.html.twig', [
            'template' => $template,
            'text' => $text,
            'modified' => $text !== $template->default,
            'channels' => $this->channelsOf($template),
            'error' => $error,
            'language' => $language,
            'languages' => $languages,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** Piece of page loaded afterwards: Meta can be slow to answer. */
    #[Route(['fr' => '/parametres/messages/{code}/etat/{channel}', 'en' => '/en/settings/messages/{code}/status/{channel}', 'de' => '/de/einstellungen/nachrichten/{code}/status/{channel}', 'es' => '/es/ajustes/mensajes/{code}/estado/{channel}', 'pt' => '/pt/definicoes/mensagens/{code}/estado/{channel}'], name: 'settings_message_status', methods: ['GET'])]
    public function status(string $code, string $channel, Request $request): Response
    {
        $language = self::language($request);
        $template = $this->template($code, $language);

        return $this->render('settings/messages/_status.html.twig', [
            'template' => $template,
            'channel' => $this->channelOf($template, $channel),
            'state' => $this->channelOf($template, $channel)->status($template, $this->templates->text($code, $language)),
            'language' => $language,
        ]);
    }

    /** Publishes the saved text again on a channel (a submission to Meta refused or put off). */
    #[Route(['fr' => '/parametres/messages/{code}/publier/{channel}', 'en' => '/en/settings/messages/{code}/publish/{channel}', 'de' => '/de/einstellungen/nachrichten/{code}/veroeffentlichen/{channel}', 'es' => '/es/ajustes/mensajes/{code}/publicar/{channel}', 'pt' => '/pt/definicoes/mensagens/{code}/publicar/{channel}'], name: 'settings_message_publish', methods: ['POST'])]
    public function publish(string $code, string $channel, Request $request): Response
    {
        $language = self::language($request);
        $template = $this->template($code, $language);
        $theChannel = $this->channelOf($template, $channel);
        if (!$this->isCsrfTokenValid('message_'.$code, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $text = $this->templates->text($code, $language);
        $error = Templates::textError($template, $text) ?? $theChannel->textError($template, $text);
        try {
            if (null !== $error) {
                throw SendRefused::translatable('%error%', ['%error%' => \is_string($error) ? t($error) : $error]);
            }
            $this->addFlash('success', $theChannel->publish($template, $text));
        } catch (SendRefused $e) {
            $this->addFlash('error', t('%channel%: %error%', ['%channel%' => $theChannel->label(), '%error%' => Translatable::of($e)]));
        }

        return $this->redirectToRoute('settings_message', ['code' => $code, ...self::query($language)]);
    }

    /** The old pages, under WhatsApp. */
    #[Route(['fr' => '/parametres/whatsapp/modele', 'en' => '/en/settings/whatsapp/template', 'de' => '/de/einstellungen/whatsapp/vorlage', 'es' => '/es/ajustes/whatsapp/plantilla', 'pt' => '/pt/definicoes/whatsapp/modelo'], name: 'legacy_whatsapp_template', methods: ['GET'])]
    #[Route(['fr' => '/parametres/whatsapp/modeles/{code}', 'en' => '/en/settings/whatsapp/templates/{code}', 'de' => '/de/einstellungen/whatsapp/vorlagen/{code}', 'es' => '/es/ajustes/whatsapp/plantillas/{code}', 'pt' => '/pt/definicoes/whatsapp/modelos/{code}'], name: 'legacy_whatsapp_fixed_template', methods: ['GET'])]
    public function oldPage(string $code = 'rappel'): Response
    {
        return $this->redirectToRoute('settings_message', ['code' => $this->template($code)->code], Response::HTTP_MOVED_PERMANENTLY);
    }

    private function template(string $code, string $language = 'fr'): MessageTemplate
    {
        if (!$this->templates->exists($code)) {
            throw $this->createNotFoundException();
        }

        return $this->templates->template($code, $language);
    }

    /** The language edited: French unless another one is asked for. */
    private static function language(Request $request): string
    {
        $language = $request->query->get('language');

        return Languages::isOffered($language) ? $language : 'fr';
    }

    /** @return array<string, string> the language in the address, except French */
    private static function query(string $language): array
    {
        return 'fr' === $language ? [] : ['language' => $language];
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
