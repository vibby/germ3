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
     * @param array<string, int> $parCanal
     */
    public static function split(array $parCanal): string
    {
        $morceaux = [];
        foreach (\App\Entity\Person::CHANNELS as $canal => $libelle) {
            if (($parCanal[$canal] ?? 0) > 0) {
                $morceaux[] = sprintf('%d par %s', $parCanal[$canal], \App\Entity\Person::CHANNEL_EMAIL === $canal ? 'e-mail' : $libelle);
            }
        }

        return implode(', ', $morceaux);
    }

    public function whatsappIsReady(): bool
    {
        return $this->settings->isConfigured();
    }

    /** Pourquoi on ne peut pas écrire à cette personne, ou null. */
    public function obstacle(\App\Entity\Person $personne): ?string
    {
        if ($personne->receivesByEmail()) {
            return null === $personne->getEmail() ? 'pas d’adresse e-mail' : null;
        }
        if ($personne->receivesByTelegram()) {
            return match (true) {
                !$this->telegramSettings->isConfigured() => 'Telegram n’est pas configuré',
                null === $personne->getTelegramChat() => 'n’a pas encore ouvert le bot Telegram',
                default => null,
            };
        }

        return match (true) {
            null === $personne->getPhone() => 'WhatsApp sans numéro',
            null === $personne->getWhatsappConsentAt() => 'WhatsApp sans son accord',
            !$this->settings->isConfigured() => 'WhatsApp n’est pas configuré',
            default => null,
        };
    }

    /**
     * Envoie le message du journal et note comment il est parti.
     *
     * @param list<string> $parametres valeurs de {{1}}, {{2}}… du modèle WhatsApp
     * @param ?string      $jetonDisponibilites lien personnel vers les disponibilités, si le message en a un
     * @param list<string> $reponses    les réponses possibles, parmi Reply::*
     *
     * @throws SendRefused
     */
    public function send(\App\Entity\SentMessage $message, string $modele, array $parametres, ?string $jetonDisponibilites = null, array $reponses = []): void
    {
        $personne = $message->getPerson();
        if ($personne->receivesByTelegram()) {
            // Court : Telegram limite les données d'un bouton à 64 octets.
            $jeton = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
            $message->byChannel(\App\Entity\Person::CHANNEL_TELEGRAM, $jeton);
            $boutons = array_map(fn (string $r) => ['texte' => Reply::label($r), 'reponse' => Reply::buttonPayload($jeton, $r)], $reponses);
            if (null !== $jetonDisponibilites) {
                $boutons[] = ['texte' => 'Mes disponibilités', 'adresse' => $this->urls->generate('availability', ['_locale' => InLanguage::of($personne), 'jeton' => $jetonDisponibilites], UrlGeneratorInterface::ABSOLUTE_URL)];
            }
            $message->sent($this->telegram->send((string) $personne->getTelegramChat(), $message->getText(), $boutons));

            return;
        }
        if (!$personne->receivesByEmail()) {
            $message->sent($this->whatsapp->sendTemplate((string) $personne->getPhone(), $modele, WhatsappSettings::LANGUAGE, $parametres, $jetonDisponibilites));

            return;
        }

        $jeton = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $message->byChannel(\App\Entity\Person::CHANNEL_EMAIL, $jeton);
        $liens = [];
        foreach ($reponses as $reponse) {
            $liens[] = ['texte' => Reply::label($reponse), 'adresse' => $this->urls->generate('reply', ['_locale' => InLanguage::of($personne), 'jeton' => $jeton, 'reponse' => $reponse], UrlGeneratorInterface::ABSOLUTE_URL)];
        }
        if (null !== $jetonDisponibilites) {
            $liens[] = ['texte' => 'Mes disponibilités', 'adresse' => $this->urls->generate('availability', ['_locale' => InLanguage::of($personne), 'jeton' => $jetonDisponibilites], UrlGeneratorInterface::ABSOLUTE_URL)];
        }
        $this->email($personne, self::subject($message), $message->getText(), $liens);
        $message->sent('email');
    }

    /** Un mot sans réponse attendue (« Merci, c'est noté »). Un échec est seulement noté dans le journal. */
    public function write(\App\Entity\Person $personne, string $texte): void
    {
        try {
            if ($personne->receivesByTelegram()) {
                if (null !== $personne->getTelegramChat()) {
                    $this->telegram->send($personne->getTelegramChat(), $texte);
                }
            } elseif ($personne->receivesByEmail()) {
                if (null !== $personne->getEmail()) {
                    $this->email($personne, 'Planning : '.mb_strimwidth($texte, 0, 60, '…'), $texte, []);
                }
            } elseif (null !== $personne->getPhone()) {
                $this->whatsapp->sendText($personne->getPhone(), $texte);
            }
        } catch (\Throwable $e) {
            $this->logger->info('Message à {nom} non envoyé : {erreur}', ['nom' => $personne->getName(), 'erreur' => $e->getMessage()]);
        }
    }

    /**
     * @param list<array{texte: string, adresse: string}> $liens
     *
     * @throws SendRefused
     */
    private function email(\App\Entity\Person $personne, string $objet, string $texte, array $liens): void
    {
        // Au pied de chaque e-mail : sans réponse possible au bot, c'est le seul chemin vers ses services et ses réglages.
        $variables = ['texte' => $texte, 'liens' => $liens, 'pied' => null === $personne->getId() ? [] : $this->personalLinks->create($personne)];
        try {
            $this->mailer->send((new Email())
                ->to((string) $personne->getEmail())
                ->subject($objet)
                ->text($this->twig->render('messagerie/email.txt.twig', $variables))
                ->html($this->twig->render('messagerie/email.html.twig', $variables)));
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
