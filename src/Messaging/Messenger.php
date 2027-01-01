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
 * Envoie les messages du planning par le canal que chaque personne a choisi.
 *
 * - WhatsApp : un modèle approuvé par Meta ; les réponses arrivent par le webhook.
 * - E-mail : le même texte ; chaque bouton devient un lien personnel vers une
 *   page de germ, où la personne confirme sa réponse (voir ReplyController).
 * - Telegram : le même texte et les mêmes boutons ; un clic revient par le
 *   webhook du bot (voir ReceptionTelegram).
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

    /** Pourquoi on ne peut pas écrire à cette personne, ou null. */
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
     * Envoie le message du journal et note comment il est parti.
     *
     * @param list<string> $parameters valeurs de {{1}}, {{2}}… du modèle WhatsApp
     * @param ?string      $availabilityToken lien personnel vers les disponibilités, si le message en a un
     * @param list<string> $replies    les réponses possibles, parmi Reply::*
     *
     * @throws SendRefused
     */
    public function send(\App\Entity\SentMessage $message, string $template, array $parameters, ?string $availabilityToken = null, array $replies = []): void
    {
        $person = $message->getPerson();
        if ($person->receivesByTelegram()) {
            // Court : Telegram limite les données d'un bouton à 64 octets.
            $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
            $message->byChannel(\App\Entity\Person::CHANNEL_TELEGRAM, $token);
            $buttons = array_map(fn (string $r) => ['texte' => Reply::label($r), 'reponse' => Reply::buttonPayload($token, $r)], $replies);
            if (null !== $availabilityToken) {
                $buttons[] = ['texte' => 'Mes disponibilités', 'adresse' => $this->urls->generate('availability', ['_locale' => InLanguage::of($person), 'token' => $availabilityToken], UrlGeneratorInterface::ABSOLUTE_URL)];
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
            $links[] = ['texte' => Reply::label($response), 'adresse' => $this->urls->generate('reply', ['_locale' => InLanguage::of($person), 'token' => $token, 'response' => $response], UrlGeneratorInterface::ABSOLUTE_URL)];
        }
        if (null !== $availabilityToken) {
            $links[] = ['texte' => 'Mes disponibilités', 'adresse' => $this->urls->generate('availability', ['_locale' => InLanguage::of($person), 'token' => $availabilityToken], UrlGeneratorInterface::ABSOLUTE_URL)];
        }
        $this->email($person, self::subject($message), $message->getText(), $links);
        $message->sent('email');
    }

    /** Un mot sans réponse attendue (« Merci, c'est noté »). Un échec est seulement noté dans le journal. */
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
            $this->logger->info('Message à {nom} non envoyé : {erreur}', ['nom' => $person->getName(), 'erreur' => $e->getMessage()]);
        }
    }

    /**
     * @param list<array{texte: string, adresse: string}> $links
     *
     * @throws SendRefused
     */
    private function email(\App\Entity\Person $person, string $subject, string $text, array $links): void
    {
        // Au pied de chaque e-mail : sans réponse possible au bot, c'est le seul chemin vers ses services et ses réglages.
        $variables = ['texte' => $text, 'liens' => $links, 'pied' => null === $person->getId() ? [] : $this->personalLinks->create($person)];
        try {
            $this->mailer->send((new Email())
                ->to((string) $person->getEmail())
                ->subject($subject)
                ->text($this->twig->render('messaging/email.txt.twig', $variables))
                ->html($this->twig->render('messaging/email.html.twig', $variables)));
        } catch (TransportExceptionInterface $e) {
            throw SendRefused::translatable('E-mail refused: %erreur%', ['%erreur%' => $e->getMessage()], $e);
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
