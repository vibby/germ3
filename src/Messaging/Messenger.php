<?php

namespace App\Messaging;

use App\Language\InLanguage;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Telegram\TelegramClient;
use App\Telegram\TelegramSettings;
use App\Whatsapp\WhatsappClient;
use App\Whatsapp\SendRefused;
use App\Whatsapp\WhatsappSettings;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * Sends the schedule's messages through the channel each person chose.
 *
 * - WhatsApp: a template approved by Meta; replies arrive through the webhook.
 * - E-mail: the same text; each button becomes a personal link to a germ
 *   page, where the person confirms their answer (see ReplyController).
 * - Telegram: the same text and the same buttons; a click comes back through
 *   the bot's webhook (see TelegramReceiver).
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

    /** Why this person cannot be written to, or null. */
    public function obstacle(\App\Entity\Person $person): ?string
    {
        if ($person->receivesByEmail()) {
            return null === $person->getEmail() ? 'pas d’adresse e-mail' : null;
        }
        if ($person->receivesByTelegram()) {
            return match (true) {
                !$this->telegramSettings->isConfigured() => 'Telegram n’est pas configuré',
                null === $person->getTelegramChat() => 'n’a pas encore ouvert le bot Telegram',
                default => null,
            };
        }

        return match (true) {
            null === $person->getPhone() => 'WhatsApp sans numéro',
            null === $person->getWhatsappConsentAt() => 'WhatsApp sans son accord',
            !$this->settings->isConfigured() => 'WhatsApp n’est pas configuré',
            default => null,
        };
    }

    /**
     * Sends the message, logs it and notes how it went.
     *
     * @param list<string> $parameters        values of {{1}}, {{2}}… of the WhatsApp template
     * @param ?string      $availabilityToken personal link to the availability page, if the message has one
     * @param list<string> $replies           the possible answers, among Reply::*
     *
     * @throws SendRefused
     */
    public function send(\App\Entity\SentMessage $message, string $template, array $parameters, ?string $availabilityToken = null, array $replies = []): void
    {
        $person = $message->getPerson();
        if ($person->receivesByTelegram()) {
            // Short: Telegram limits a button's data to 64 bytes.
            $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
            $message->byChannel(\App\Entity\Person::CHANNEL_TELEGRAM, $token);
            $buttons = array_map(fn (string $r) => ['text' => Reply::label($r), 'response' => Reply::buttonPayload($token, $r)], $replies);
            if (null !== $availabilityToken) {
                $buttons[] = ['text' => 'Mes disponibilités', 'address' => $this->urls->generate('availability', ['_locale' => InLanguage::of($person), 'token' => $availabilityToken], UrlGeneratorInterface::ABSOLUTE_URL)];
            }
            $message->sent($this->telegram->send((string) $person->getTelegramChat(), $message->getText(), $buttons));

            return;
        }
        if (!$person->receivesByEmail()) {
            $message->sent($this->whatsapp->sendTemplate((string) $person->getPhone(), $template, WhatsappSettings::LANGUAGE, $parameters, $availabilityToken));

            return;
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $message->byChannel(\App\Entity\Person::CHANNEL_EMAIL, $token);
        $links = [];
        foreach ($replies as $response) {
            $links[] = ['text' => Reply::label($response), 'address' => $this->urls->generate('reply', ['_locale' => InLanguage::of($person), 'token' => $token, 'response' => $response], UrlGeneratorInterface::ABSOLUTE_URL)];
        }
        if (null !== $availabilityToken) {
            $links[] = ['text' => 'Mes disponibilités', 'address' => $this->urls->generate('availability', ['_locale' => InLanguage::of($person), 'token' => $availabilityToken], UrlGeneratorInterface::ABSOLUTE_URL)];
        }
        $this->email($person, self::subject($message), $message->getText(), $links);
        $message->sent('email');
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
                    $this->email($person, 'Planning : '.mb_strimwidth($text, 0, 60, '…'), $text, []);
                }
            } elseif (null !== $person->getPhone()) {
                $this->whatsapp->sendText($person->getPhone(), $text);
            }
        } catch (\Throwable $e) {
            $this->logger->info('Message à {nom} non envoyé : {erreur}', ['name' => $person->getName(), 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param list<array{texte: string, adresse: string}> $links
     *
     * @throws SendRefused
     */
    private function email(\App\Entity\Person $person, string $subject, string $text, array $links): void
    {
        // At the foot of every e-mail: with no way to answer the bot, it is the only path to their services and settings.
        $variables = ['text' => $text, 'links' => $links, 'footer' => null === $person->getId() ? [] : $this->personalLinks->create($person)];
        try {
            $this->mailer->send((new Email())
                ->to((string) $person->getEmail())
                ->subject($subject)
                ->text($this->twig->render('messaging/email.txt.twig', $variables))
                ->html($this->twig->render('messaging/email.html.twig', $variables)));
        } catch (TransportExceptionInterface $e) {
            throw SendRefused::translatable('E-mail refused: %error%', ['%error%' => $e->getMessage()], $e);
        }
    }

    private static function subject(\App\Entity\SentMessage $message): string
    {
        $date = \App\Planning\Sync\Synchronizer::readableDate($message->getDate()->format('Y-m-d'));

        return match (true) {
            null !== $message->getRequest() => sprintf('Planning : une place à reprendre le %s', $date),
            \App\Entity\SentMessage::SUBJECT_AVAILABILITY === $message->getSubject() => 'Planning : tes disponibilités',
            \App\Entity\SentMessage::SUBJECT_SERVICES === $message->getSubject() => 'Planning : tes services du trimestre',
            default => sprintf('Planning : rappel pour le %s', $date),
        };
    }
}
