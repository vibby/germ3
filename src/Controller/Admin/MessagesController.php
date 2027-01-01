<?php

namespace App\Controller\Admin;

use App\Language\Languages;
use App\Language\Phrases;
use App\Language\Translatable;
use App\Messaging\Channels\Channels;
use App\Messaging\Channels\MessageChannel;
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

    #[Route(['fr' => '/fr/parametres/messages', 'en' => '/en/settings/messages', 'de' => '/de/einstellungen/nachrichten', 'es' => '/es/ajustes/mensajes', 'pt' => '/pt/definicoes/mensagens'], name: 'settings_messages', methods: ['GET'])]
    public function list(Request $request, \App\Repository\PersonRepository $people): Response
    {
        $messages = [];
        foreach ($this->templates->all() as $code => $template) {
            $modified = array_values(array_filter(Templates::languages(), fn (string $l) => $this->templates->isModified($code, $l)));
            $messages[] = ['template' => $template, 'text' => $this->templates->text($code), 'modified' => array_map(static fn (string $l) => \Locale::getDisplayLanguage($l, $request->getLocale()), $modified), 'channels' => $this->channelsOf($template)];
        }

        // Which languages are worth submitting and reviewing first.
        $readers = [];
        foreach ($people->countByLanguage() as $language => $n) {
            $readers[] = ['name' => \Locale::getDisplayLanguage($language, $request->getLocale()), 'count' => $n];
        }

        return $this->render('settings/messages/list.html.twig', ['messages' => $messages, 'readers' => $readers]);
    }

    #[Route(['fr' => '/fr/parametres/messages/{code}', 'en' => '/en/settings/messages/{code}', 'de' => '/de/einstellungen/nachrichten/{code}', 'es' => '/es/ajustes/mensajes/{code}', 'pt' => '/pt/definicoes/mensagens/{code}'], name: 'settings_message', methods: ['GET', 'POST'])]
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
                $this->saveAndPublish($code, $language, $text, $request->request->has('restore') ? 'Original text restored.' : 'Text saved.');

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
    #[Route(['fr' => '/fr/parametres/messages/{code}/etat/{channel}', 'en' => '/en/settings/messages/{code}/status/{channel}', 'de' => '/de/einstellungen/nachrichten/{code}/status/{channel}', 'es' => '/es/ajustes/mensajes/{code}/estado/{channel}', 'pt' => '/pt/definicoes/mensagens/{code}/estado/{channel}'], name: 'settings_message_status', methods: ['GET'])]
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
    #[Route(['fr' => '/fr/parametres/messages/{code}/publier/{channel}', 'en' => '/en/settings/messages/{code}/publish/{channel}', 'de' => '/de/einstellungen/nachrichten/{code}/veroeffentlichen/{channel}', 'es' => '/es/ajustes/mensajes/{code}/publicar/{channel}', 'pt' => '/pt/definicoes/mensagens/{code}/publicar/{channel}'], name: 'settings_message_publish', methods: ['POST'])]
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

    /**
     * The French text and its translation side by side, for a person who speaks the language: each
     * message (text and buttons) and the short sentences sent to people. As a page or a CSV file.
     */
    #[Route(['fr' => '/fr/parametres/relecture-des-messages', 'en' => '/en/settings/message-review', 'de' => '/de/einstellungen/nachrichten-pruefung', 'es' => '/es/ajustes/revision-de-mensajes', 'pt' => '/pt/definicoes/revisao-de-mensagens'], name: 'settings_messages_review', methods: ['GET', 'POST'])]
    public function review(Request $request, \Symfony\Contracts\Translation\TranslatorInterface $translator, \App\Repository\PersonRepository $people, \App\Messaging\TranslationReview $review): Response
    {
        $language = (string) $request->query->get('language', 'en');
        if ('fr' === $language || !\in_array($language, Templates::languages(), true)) {
            $language = 'en';
        }
        $sections = $review->sections($language);

        if ('csv' === $request->query->get('format')) {
            $file = fopen('php://temp', 'r+') ?: throw new \RuntimeException('No temporary stream for the CSV file.');
            $cell = static fn (string $text): string => $translator->trans($text);
            fputcsv($file, [$cell('Message'), $cell('Part'), Languages::NAMES['fr'], Languages::NAMES[$language], $cell('Correction')], ',', '"', '');
            foreach ($sections as $section) {
                foreach ($section['rows'] as $row) {
                    fputcsv($file, [$translator->trans($section['title']), $cell($row['part']), $row['fr'], $row['other'], ''], ',', '"', '');
                }
            }
            rewind($file);

            return new Response("\u{FEFF}".stream_get_contents($file), 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => sprintf('attachment; filename="germ-messages-%s.csv"', $language),
            ]);
        }

        // A link to give to a person who speaks the language: shown once, on this answer alone.
        $newLink = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('review_link', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            [, $token] = $review->createLink($language, (string) $request->request->get('label'));
            $newLink = $this->generateUrl('review', ['token' => $token, '_locale' => $language], \Symfony\Component\Routing\Generator\UrlGeneratorInterface::ABSOLUTE_URL);
        }

        $response = $this->render('settings/messages/review.html.twig', [
            'language' => $language,
            'languages' => array_diff_key(Languages::NAMES, ['fr' => true]),
            'language_in_page' => \Locale::getDisplayLanguage($language, $request->getLocale()),
            'readers' => $people->countByLanguage(),
            'messages' => array_slice($sections, 0, -1),
            'sentences' => ([] === $sections ? [] : $sections[\count($sections) - 1]['rows']),
            'links' => array_values(array_filter($review->links(), static fn ($l) => $l->getLanguage() === $language)),
            'proposals' => array_map(static fn ($p) => ['proposal' => $p, 'subject' => $review->subject($p)], $review->pending($language)),
            'new_link' => $newLink,
        ]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** Keeps a message's text in a language and gives it to its channels (Meta reviews WhatsApp's). */
    private function saveAndPublish(string $code, string $language, string $text, string $saved): void
    {
        $template = $this->template($code, $language);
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
        $this->addFlash('success', new Phrases($saved, ...$done));
        foreach ($failures as $failure) {
            $this->addFlash('error', $failure);
        }
    }

    #[Route(['fr' => '/fr/parametres/relecture-des-messages/liens/{id}/retirer', 'en' => '/en/settings/message-review/links/{id}/revoke', 'de' => '/de/einstellungen/nachrichten-pruefung/links/{id}/widerrufen', 'es' => '/es/ajustes/revision-de-mensajes/enlaces/{id}/revocar', 'pt' => '/pt/definicoes/revisao-de-mensagens/ligacoes/{id}/revogar'], name: 'settings_review_link_revoke', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function revokeReviewLink(\App\Entity\ReviewLink $link, Request $request, \Doctrine\ORM\EntityManagerInterface $em, \Psr\Clock\ClockInterface $clock): Response
    {
        if (!$this->isCsrfTokenValid('review_link_revoke_'.$link->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $link->revoke($clock->now());
        $em->flush();
        $this->addFlash('success', 'The link no longer works.');

        return $this->redirectToRoute('settings_messages_review', ['language' => $link->getLanguage(), '_fragment' => 'review-links']);
    }

    /** Accepts a proposed correction, which is then saved and published like a text typed here, or refuses it. */
    #[Route(['fr' => '/fr/parametres/relecture-des-messages/propositions/{id}', 'en' => '/en/settings/message-review/proposals/{id}', 'de' => '/de/einstellungen/nachrichten-pruefung/vorschlaege/{id}', 'es' => '/es/ajustes/revision-de-mensajes/propuestas/{id}', 'pt' => '/pt/definicoes/revisao-de-mensagens/propostas/{id}'], name: 'settings_review_proposal', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function decideProposal(\App\Entity\TranslationProposal $proposal, Request $request, \Doctrine\ORM\EntityManagerInterface $em, \Psr\Clock\ClockInterface $clock, \App\Messaging\Outgoing $outgoing): Response
    {
        if (!$this->isCsrfTokenValid('review_proposal_'.$proposal->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $back = $this->redirectToRoute('settings_messages_review', ['language' => $proposal->getLanguage(), '_fragment' => 'review-proposals']);
        if (!$proposal->isPending()) {
            return $back;
        }
        if ('accept' !== $request->request->get('decision')) {
            $proposal->decide(false, $clock->now());
            $em->flush();
            $this->addFlash('success', 'Proposal refused.');

            return $back;
        }
        $language = $proposal->getLanguage();
        $text = $proposal->getProposed();
        if (\App\Entity\TranslationProposal::MESSAGE === $proposal->getKind()) {
            $code = $proposal->getTarget();
            $error = $this->textError($this->template($code, $language), $text);
            if (null !== $error) {
                $this->addFlash('error', t('This proposal cannot be accepted as it is: %error%', ['%error%' => $error]));

                return $back;
            }
            $proposal->decide(true, $clock->now());
            $em->flush();
            $this->saveAndPublish($code, $language, $text, 'Proposal accepted.');

            return $back;
        }
        $error = \App\Messaging\TranslationReview::sentenceError($proposal->getTarget(), $text);
        if (null !== $error) {
            $this->addFlash('error', t('This proposal cannot be accepted as it is: %error%', ['%error%' => t($error)]));

            return $back;
        }
        $outgoing->save($proposal->getTarget(), $language, $text);
        $proposal->decide(true, $clock->now());
        $em->flush();
        $this->addFlash('success', 'Proposal accepted.');

        return $back;
    }

    /** Piece of the list loaded afterwards: where each language's version stands at Meta. */
    #[Route(['fr' => '/fr/parametres/messages/{code}/langues', 'en' => '/en/settings/messages/{code}/languages', 'de' => '/de/einstellungen/nachrichten/{code}/sprachen', 'es' => '/es/ajustes/mensajes/{code}/idiomas', 'pt' => '/pt/definicoes/mensagens/{code}/idiomas'], name: 'settings_message_languages', methods: ['GET'])]
    public function languages(string $code): Response
    {
        $whatsapp = $this->whatsapp($this->template($code));
        // Meta gives every language at once.
        $atMeta = $whatsapp->versions($this->template($code));
        $versions = [];
        foreach (Templates::languages() as $language) {
            $versions[$language] = ['name' => Languages::NAMES[$language], ...$whatsapp->versionState($this->template($code, $language), $this->templates->text($code, $language), $atMeta)];
        }

        return $this->render('settings/messages/_languages.html.twig', [
            'template' => $this->template($code),
            'versions' => $versions,
            'toSubmit' => [] !== array_filter($versions, static fn (array $v) => $v['toSubmit']),
        ]);
    }

    /** Submits to Meta every language whose text it lacks; the others are left as they are. */
    #[Route(['fr' => '/fr/parametres/messages/{code}/publier-les-langues', 'en' => '/en/settings/messages/{code}/publish-languages', 'de' => '/de/einstellungen/nachrichten/{code}/sprachen-veroeffentlichen', 'es' => '/es/ajustes/mensajes/{code}/publicar-idiomas', 'pt' => '/pt/definicoes/mensagens/{code}/publicar-idiomas'], name: 'settings_message_publish_languages', methods: ['POST'])]
    public function publishLanguages(string $code, Request $request): Response
    {
        $whatsapp = $this->whatsapp($this->template($code));
        if (!$this->isCsrfTokenValid('message_'.$code, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $atMeta = $whatsapp->versions($this->template($code));
        foreach (Templates::languages() as $language) {
            $template = $this->template($code, $language);
            $text = $this->templates->text($code, $language);
            if (!$whatsapp->versionState($template, $text, $atMeta)['toSubmit']) {
                continue;
            }
            $name = ['%language%' => Languages::NAMES[$language]];
            $error = Templates::textError($template, $text) ?? $whatsapp->textError($template, $text);
            try {
                if (null !== $error) {
                    throw SendRefused::translatable('%error%', ['%error%' => \is_string($error) ? t($error) : $error]);
                }
                $result = $whatsapp->publish($template, $text);
                $this->addFlash('success', t('%language%: %result%', [...$name, '%result%' => t($result)]));
            } catch (SendRefused $e) {
                $this->addFlash('error', t('%language%: %result%', [...$name, '%result%' => Translatable::of($e)]));
            }
        }

        return $this->redirect($this->generateUrl('settings_messages').'#message-'.$code);
    }

    /** The old pages, under WhatsApp. */
    #[Route(['fr' => '/fr/parametres/whatsapp/modele', 'en' => '/en/settings/whatsapp/template', 'de' => '/de/einstellungen/whatsapp/vorlage', 'es' => '/es/ajustes/whatsapp/plantilla', 'pt' => '/pt/definicoes/whatsapp/modelo'], name: 'legacy_whatsapp_template', methods: ['GET'])]
    #[Route(['fr' => '/fr/parametres/whatsapp/modeles/{code}', 'en' => '/en/settings/whatsapp/templates/{code}', 'de' => '/de/einstellungen/whatsapp/vorlagen/{code}', 'es' => '/es/ajustes/whatsapp/plantillas/{code}', 'pt' => '/pt/definicoes/whatsapp/modelos/{code}'], name: 'legacy_whatsapp_fixed_template', methods: ['GET'])]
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

    /** The WhatsApp channel, for a message sent through a template approved at Meta. */
    private function whatsapp(MessageTemplate $template): \App\Messaging\Channels\WhatsappChannel
    {
        $channel = $this->channelsOf($template)['whatsapp'] ?? null;
        if (!$channel instanceof \App\Messaging\Channels\WhatsappChannel || !$channel->statusIsSlow($template)) {
            throw $this->createNotFoundException();
        }

        return $channel;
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
