<?php

namespace App\Telegram;

use App\Entity\ReceivedMessage;
use App\Entity\Person;
use App\Repository\ReceivedMessageRepository;
use App\Messaging\Responder;
use App\Messaging\Reply;
use App\Repository\SentMessageRepository;
use App\Repository\PersonRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Ce que le bot reçoit :
 * - « /start jeton », quand la personne l'ouvre par son lien : la conversation est reliée à sa fiche ;
 * - un clic sur un bouton d'un message du planning : la réponse est appliquée ;
 * - « /stop » : la conversation est déliée ;
 * - un autre texte d'une personne reliée : il est gardé pour la page Messages.
 *   Celui d'une conversation inconnue n'est pas gardé.
 */
final class TelegramReceiver
{
    public const UNKNOWN = 'Je ne sais pas encore qui tu es : ouvre le lien Telegram reçu de ton responsable de planning.';

    public function __construct(
        private readonly \App\Repository\PersonRepository $people,
        private readonly \App\Repository\SentMessageRepository $messages,
        private readonly \App\Repository\ReceivedMessageRepository $received,
        private readonly Responder $responder,
        private readonly TelegramClient $client,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly \App\Messaging\PersonalSpace $personalSpace,
    ) {
    }

    /** @param array<mixed> $notification une « Update » de Telegram */
    public function handle(array $notification): void
    {
        if (\is_array($notification['callback_query'] ?? null)) {
            $this->click($notification['callback_query']);
        } elseif (\is_array($notification['message'] ?? null)) {
            $this->message($notification['message']);
        }
    }

    /** @param array<mixed> $message */
    private function message(array $message): void
    {
        $chat = self::identifier($message['chat']['id'] ?? null);
        $text = \is_string($message['text'] ?? null) ? trim($message['text']) : '';
        // Les groupes ne sont pas des conversations avec une personne.
        if (null === $chat || 'private' !== ($message['chat']['type'] ?? null)) {
            return;
        }

        if (1 === preg_match('#^/start(?:@\w+)?(?:\s+(\S+))?$#', $text, $m)) {
            $this->start($chat, $m[1] ?? '');
        } elseif (1 === preg_match('#^/stop(?:@\w+)?$#', $text)) {
            foreach ($this->people->findBy(['telegramChat' => $chat]) as $person) {
                $person->unlinkTelegram();
            }
            $this->em->flush();
            $this->write($chat, 'C’est noté : tu ne recevras plus les messages du planning ici. Préviens ton responsable pour les recevoir autrement.');
        } elseif ('' !== $text) {
            $this->keep($chat, $message, $text);
        }
    }

    /** @param array<mixed> $message */
    private function keep(string $chat, array $message, string $text): void
    {
        $person = $this->people->findOneBy(['telegramChat' => $chat]);
        if (null === $person) {
            $this->write($chat, self::UNKNOWN);

            return;
        }
        // Telegram renvoie la notification s'il n'a pas eu de réponse à temps.
        $identifier = sprintf('telegram:%s:%s', $chat, self::identifier($message['message_id'] ?? null) ?? bin2hex(random_bytes(8)));
        if (null !== $this->received->findOneBy(['externalId' => $identifier])) {
            return;
        }
        $name = trim(implode(' ', array_filter([$message['from']['first_name'] ?? null, $message['from']['last_name'] ?? null], 'is_string')));
        $sentAt = \is_int($message['date'] ?? null) ? (new \DateTimeImmutable())->setTimestamp($message['date']) : $this->clock->now();
        $this->em->persist(\App\Entity\ReceivedMessage::byTelegram($identifier, $person, mb_substr($name, 0, 255), $text, $sentAt));
        $this->em->flush();
        // Le bot ne sait pas répondre : il donne les liens vers les réglages et les prochains services.
        $response = $this->personalSpace->response($person);
        if (null !== $response) {
            $this->write($chat, $response['texte'], $response['liens']);
        }
    }

    private function start(string $chat, string $token): void
    {
        $now = $this->clock->now();
        $person = '' === $token ? null : $this->people->findOneBy(['telegramToken' => hash('sha256', $token)]);
        if (null === $person || !$person->telegramTokenValid($token, $now)) {
            $already = $this->people->findOneBy(['telegramChat' => $chat]);
            $this->write($chat, null !== $already
                ? sprintf('Bonjour %s ! Tu reçois déjà ici les messages du planning.', self::firstName($already))
                : 'Ce lien ne marche plus, ou il est incomplet. Demande un nouveau lien à ton responsable de planning.');

            return;
        }
        $person->linkTelegram($chat, $now);
        $person->chooseChannel(\App\Entity\Person::CHANNEL_TELEGRAM);
        $this->em->flush();
        $this->write($chat, sprintf('Bonjour %s, c’est Onésime, l’assistant du planning. C’est noté : tu recevras ici les rappels et les messages du planning. Écris /stop pour ne plus les recevoir.', self::firstName($person)));
    }

    /** @param array<mixed> $click */
    private function click(array $click): void
    {
        $id = self::identifier($click['id'] ?? null);
        $chat = self::identifier($click['from']['id'] ?? null);
        $button = Reply::readButton(\is_string($click['data'] ?? null) ? $click['data'] : '');
        if (null === $id || null === $chat) {
            return;
        }
        $message = null === $button ? null : $this->messages->byReplyToken($button[0]);
        // Le bouton doit venir de la conversation de la personne à qui le message a été envoyé.
        if (null === $message || $message->getPerson()->getTelegramChat() !== $chat
            || !\in_array($button[1], $this->responder->possible($message), true)) {
            $this->client->acknowledgeClick($id, 'Ce bouton ne marche plus.');

            return;
        }
        if ($this->responder->isPast($message, $button[1])) {
            $this->client->acknowledgeClick($id, 'This Saturday is over.');

            return;
        }

        $thanks = $this->responder->apply($message, $button[1], \App\Entity\Person::CHANNEL_TELEGRAM);
        $this->em->flush();
        $this->client->acknowledgeClick($id, Reply::label($button[1]));
        $this->write($chat, $thanks);
    }

    /** @param list<array{texte: string, adresse: string}> $links boutons qui ouvrent une page */
    private function write(string $chat, string $text, array $links = []): void
    {
        if ('' === $text) {
            return;
        }
        try {
            $this->client->send($chat, $text, $links);
        } catch (\Throwable $e) {
            $this->logger->info('Réponse Telegram non envoyée : {erreur}', ['erreur' => $e->getMessage()]);
        }
    }

    private static function identifier(mixed $value): ?string
    {
        return \is_int($value) || (\is_string($value) && '' !== $value) ? (string) $value : null;
    }

    private static function firstName(\App\Entity\Person $person): string
    {
        return $person->getFirstName();
    }
}
