<?php

namespace App\Messaging;

use App\Language\InLanguage;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Telegram\TelegramClient;
use App\Telegram\TelegramSettings;
use App\Whatsapp\WhatsappClient;
use App\Messaging\Templates\Templates;
use App\Whatsapp\SendRefused;
use App\Whatsapp\TemplateNotInLanguage;
use App\Whatsapp\WhatsappSettings;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * Sends the schedule's messages through the channel each person chose, in their language.
 *
 * - WhatsApp: a template approved by Meta; replies arrive through the webhook.
 * - E-mail: the same text; each button becomes a personal link to a germ
 *   page, where the person confirms their answer (see ReplyController).
 * - Telegram: the same text and the same buttons; a click comes back through
 *   the bot's webhook (see TelegramReceiver).
 *
 * On WhatsApp, a language whose version Meta has not approved yet is replaced by
 * English, then French: the message goes on time, in a language Meta has.
 */
final class Messenger
{
    public function __construct(
        private readonly WhatsappClient $whatsapp,
        private readonly WhatsappSettings $settings,
        private readonly TelegramClient $telegram,
        private readonly TelegramSettings $telegramSettings,
        private readonly MailerInterface $mailer,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
        private readonly PersonalLinks $personalLinks,
        private readonly Templates $templates,
        private readonly Outgoing $outgoing,
        private readonly InLanguage $inLanguage,
    ) {
    }

    /**
     * « 1 par WhatsApp, 2 par e-mail ».
     *
     * @param array<string, int> $byChannel
     */
    public static function split(array $byChannel): string
    {
        $parts = [];
        foreach (\App\Entity\Person::CHANNELS as $channel => $label) {
            if (($byChannel[$channel] ?? 0) > 0) {
                $parts[] = sprintf('%d par %s', $byChannel[$channel], \App\Entity\Person::CHANNEL_EMAIL === $channel ? 'e-mail' : $label);
            }
        }

        return implode(', ', $parts);
    }

    public function whatsappIsReady(): bool
    {
        return $this->settings->isConfigured();
    }

    /** Why this person cannot be written to, as a translation key, or null. */
    public function obstacle(\App\Entity\Person $person): ?string
    {
        if ($person->receivesByEmail()) {
            return null === $person->getEmail() ? 'no e-mail address' : null;
        }
        if ($person->receivesByTelegram()) {
            return match (true) {
                !$this->telegramSettings->isConfigured() => 'Telegram is not configured',
                null === $person->getTelegramChat() => 'has not opened the Telegram bot yet',
                default => null,
            };
        }

        return match (true) {
            null === $person->getPhone() => 'WhatsApp without a number',
            null === $person->getWhatsappConsentAt() => 'WhatsApp without their consent',
            !$this->settings->isConfigured() => 'WhatsApp is not configured',
            default => null,
        };
    }

    /**
     * Sends the message, logs it and notes how it went. Its text becomes the one sent, in the
     * language it went in.
     *
     * @param string                          $code              the message, among Templates::CODES
     * @param callable(string): list<string>  $parameters        values of {{1}}, {{2}}… in a language
     * @param ?string                         $availabilityToken personal link to the availability page, if the message has one
     * @param list<string>                    $replies           the possible answers, among Reply::*
     *
     * @throws SendRefused
     */
    public function send(\App\Entity\SentMessage $message, string $code, callable $parameters, ?string $availabilityToken = null, array $replies = []): void
    {
        $person = $message->getPerson();
        $language = InLanguage::of($person);
        if ($person->receivesByTelegram() || $person->receivesByEmail()) {
            $message->rewrite($this->templates->fill($code, $parameters($language), $language));
        }
        $availabilityButton = $this->templates->template($code, $language)->linkButton;
        if ($person->receivesByTelegram()) {
            // Short: Telegram limits a button's data to 64 bytes.
            $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
            $message->byChannel(\App\Entity\Person::CHANNEL_TELEGRAM, $token);
            $buttons = array_map(fn (string $r) => ['text' => $this->templates->inLanguage(Reply::label($r), $language), 'response' => Reply::buttonPayload($token, $r)], $replies);
            if (null !== $availabilityToken) {
                $buttons[] = ['text' => $availabilityButton, 'address' => $this->urls->generate('availability', ['_locale' => $language, 'token' => $availabilityToken], UrlGeneratorInterface::ABSOLUTE_URL)];
            }
            $message->sent($this->telegram->send((string) $person->getTelegramChat(), $message->getText(), $buttons));

            return;
        }
        if (!$person->receivesByEmail()) {
            $this->sendOnWhatsapp($message, $code, $parameters, $availabilityToken);

            return;
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $message->byChannel(\App\Entity\Person::CHANNEL_EMAIL, $token);
        $links = [];
        foreach ($replies as $response) {
            $links[] = ['text' => $this->templates->inLanguage(Reply::label($response), $language), 'address' => $this->urls->generate('reply', ['_locale' => $language, 'token' => $token, 'response' => $response], UrlGeneratorInterface::ABSOLUTE_URL)];
        }
        if (null !== $availabilityToken) {
            $links[] = ['text' => $availabilityButton, 'address' => $this->urls->generate('availability', ['_locale' => $language, 'token' => $availabilityToken], UrlGeneratorInterface::ABSOLUTE_URL)];
        }
        $this->email($person, $this->subject($message), $message->getText(), $links);
        $message->sent('email');
    }

    /**
     * The template in the person's language, or else in English, or else in French.
     *
     * @param callable(string): list<string> $parameters
     *
     * @throws SendRefused
     */
    private function sendOnWhatsapp(\App\Entity\SentMessage $message, string $code, callable $parameters, ?string $availabilityToken): void
    {
        $person = $message->getPerson();
        $name = (string) $this->templates->template($code)->whatsappName;
        $languages = MessageLanguage::whatsappOrder(InLanguage::of($person));
        foreach ($languages as $i => $language) {
            $values = $parameters($language);
            try {
                $identifier = $this->whatsapp->sendTemplate((string) $person->getPhone(), $name, MessageLanguage::meta($language), $values, $availabilityToken);
            } catch (TemplateNotInLanguage $e) {
                if ($i === \count($languages) - 1) {
                    throw $e;
                }
                continue;
            }
            $message->rewrite($this->templates->fill($code, $values, $language));
            $message->sent($identifier);

            return;
        }
    }

    /** A word with no answer expected ("Merci, c'est noté"). A failure is only noted in the log. */
    public function write(\App\Entity\Person $person, string $text): void
    {
        try {
            if ($person->receivesByTelegram()) {
                if (null !== $person->getTelegramChat()) {
                    $this->telegram->send($person->getTelegramChat(), $text);
                }
            } elseif ($person->receivesByEmail()) {
                if (null !== $person->getEmail()) {
                    $this->email($person, $this->outgoing->to($person, 'Schedule: %text%', ['%text%' => mb_strimwidth($text, 0, 60, '…')]), $text, []);
                }
            } elseif (null !== $person->getPhone()) {
                $this->whatsapp->sendText($person->getPhone(), $text);
            }
        } catch (\Throwable $e) {
            $this->logger->info('Message to {name} not sent: {error}', ['name' => $person->getName(), 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param list<array{text: string, address: string}> $links
     *
     * @throws SendRefused
     */
    private function email(\App\Entity\Person $person, string $subject, string $text, array $links): void
    {
        // At the foot of every e-mail: with no way to answer the bot, it is the only path to their services and settings.
        $language = InLanguage::of($person);
        $variables = ['text' => $text, 'links' => $links, 'footer' => null === $person->getId() ? [] : $this->personalLinks->create($person), 'language' => $language];
        // The e-mail's own words (the note on personal links) in the person's language.
        [$plain, $html] = $this->inLanguage->run($language, fn (): array => [
            $this->twig->render('messaging/email.txt.twig', $variables),
            $this->twig->render('messaging/email.html.twig', $variables),
        ]);
        try {
            $this->mailer->send((new Email())
                ->to((string) $person->getEmail())
                ->subject($subject)
                ->text($plain)
                ->html($html));
        } catch (TransportExceptionInterface $e) {
            throw SendRefused::translatable('E-mail refused: %error%', ['%error%' => $e->getMessage()], $e);
        }
    }

    private function subject(\App\Entity\SentMessage $message): string
    {
        $person = $message->getPerson();
        $date = ['%date%' => MessageLanguage::day($message->getDate()->format('Y-m-d'), InLanguage::of($person))];

        return match (true) {
            null !== $message->getRequest() => $this->outgoing->to($person, 'Schedule: a place to take over on %date%', $date),
            \App\Entity\SentMessage::SUBJECT_AVAILABILITY === $message->getSubject() => $this->outgoing->to($person, 'Schedule: your availability'),
            \App\Entity\SentMessage::SUBJECT_SERVICES === $message->getSubject() => $this->outgoing->to($person, 'Schedule: your services for the quarter'),
            default => $this->outgoing->to($person, 'Schedule: reminder for %date%', $date),
        };
    }
}
