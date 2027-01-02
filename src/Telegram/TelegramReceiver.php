<?php

namespace App\Telegram;

use App\Entity\Person;
use App\Entity\ReceivedMessage;
use App\Messaging\Reply;
use App\Messaging\Responder;
use App\Repository\PersonRepository;
use App\Repository\ReceivedMessageRepository;
use App\Repository\SentMessageRepository;
use App\Support\Values;
use App\Whatsapp\DemoTour;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * What the bot receives:
 * - "/start token", when the person opens it through their link: the conversation is linked to their record;
 * - a click on a button of a schedule message: the answer is applied;
 * - "/stop": the conversation is unlinked;
 * - another text from a linked person: it is kept for the Messages page.
 *   One from an unknown conversation is not kept: the bot says who it is and offers the demo (DemoTour), whose
 *   clicks are not kept either.
 */
final class TelegramReceiver
{
    public function __construct(
        private readonly PersonRepository $people,
        private readonly SentMessageRepository $messages,
        private readonly ReceivedMessageRepository $received,
        private readonly Responder $responder,
        private readonly TelegramClient $client,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly \App\Messaging\PersonalSpace $personalSpace,
        private readonly DemoTour $demo,
    ) {
    }

    /** @param array<mixed> $notification a Telegram "Update" */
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
        $chat = self::identifier(Values::at($message, 'chat', 'id'));
        $text = \is_string($message['text'] ?? null) ? trim($message['text']) : '';
        // Groups are not conversations with a person.
        if (null === $chat || 'private' !== Values::at($message, 'chat', 'type')) {
            return;
        }

        $language = DemoTour::telegramLanguage(Values::nullableString($message, 'from', 'language_code'));
        if (1 === preg_match('#^/start(?:@\w+)?(?:\s+(\S+))?$#', $text, $m)) {
            $this->start($chat, $m[1] ?? '', $language);
        } elseif (1 === preg_match('#^/stop(?:@\w+)?$#', $text)) {
            foreach ($this->people->findBy(['telegramChat' => $chat]) as $person) {
                $person->unlinkTelegram();
            }
            $this->em->flush();
            $this->write($chat, 'C’est noté : tu ne recevras plus les messages du planning ici. Préviens ton responsable pour les recevoir autrement.');
        } elseif ('' !== $text) {
            $this->keep($chat, $message, $text, $language);
        }
    }

    /** @param array<mixed> $message */
    private function keep(string $chat, array $message, string $text, string $language): void
    {
        $person = $this->people->findOneBy(['telegramChat' => $chat]);
        if (null === $person) {
            $this->demo->introduceOnTelegram($chat, $language);

            return;
        }
        // Telegram sends the notification again if it got no answer in time.
        $identifier = sprintf('telegram:%s:%s', $chat, self::identifier($message['message_id'] ?? null) ?? bin2hex(random_bytes(8)));
        if (null !== $this->received->findOneBy(['externalId' => $identifier])) {
            return;
        }
        $name = trim(implode(' ', array_filter([Values::nullableString($message, 'from', 'first_name'), Values::nullableString($message, 'from', 'last_name')])));
        $sentAt = \is_int($message['date'] ?? null) ? (new \DateTimeImmutable())->setTimestamp($message['date']) : $this->clock->now();
        $this->em->persist(ReceivedMessage::byTelegram($identifier, $person, mb_substr($name, 0, 255), $text, $sentAt));
        $this->em->flush();
        // The bot cannot answer: it gives the links to the settings and the next services.
        $response = $this->personalSpace->response($person);
        if (null !== $response) {
            $this->write($chat, $response['text'], $response['links']);
        }
    }

    private function start(string $chat, string $token, string $language): void
    {
        $now = $this->clock->now();
        // The bot opened without a link ("Start" after finding it): who it is, and the demo.
        if ('' === $token && null === $this->people->findOneBy(['telegramChat' => $chat])) {
            $this->demo->introduceOnTelegram($chat, $language, true);

            return;
        }
        $person = '' === $token ? null : $this->people->findOneBy(['telegramToken' => hash('sha256', $token)]);
        if (null === $person || !$person->telegramTokenValid($token, $now)) {
            $already = $this->people->findOneBy(['telegramChat' => $chat]);
            $this->write($chat, null !== $already
                ? sprintf('Bonjour %s ! Tu reçois déjà ici les messages du planning.', self::firstName($already))
                : 'Ce lien ne marche plus, ou il est incomplet. Demande un nouveau lien à ton responsable de planning.');

            return;
        }
        $person->linkTelegram($chat, $now);
        $person->chooseChannel(Person::CHANNEL_TELEGRAM);
        $this->em->flush();
        $this->write($chat, sprintf('Bonjour %s, c’est Onésime, l’assistant du planning. C’est noté : tu recevras ici les rappels et les messages du planning. Écris /stop pour ne plus les recevoir.', self::firstName($person)));
    }

    /** @param array<mixed> $click */
    private function click(array $click): void
    {
        $id = self::identifier($click['id'] ?? null);
        $chat = self::identifier(Values::at($click, 'from', 'id'));
        $data = \is_string($click['data'] ?? null) ? $click['data'] : '';
        $button = Reply::readButton($data);
        if (null === $id || null === $chat) {
            return;
        }
        if (str_starts_with($data, DemoTour::PREFIX)) {
            $this->client->acknowledgeClick($id, '');
            $this->demo->playOnTelegram($chat, substr($data, \strlen(DemoTour::PREFIX)), DemoTour::telegramLanguage(Values::nullableString($click, 'from', 'language_code')), $id);

            return;
        }
        $message = null === $button ? null : $this->messages->byReplyToken($button[0]);
        // The button must come from the conversation of the person the message was sent to.
        if (null === $message || $message->getPerson()->getTelegramChat() !== $chat
            || !\in_array($button[1], $this->responder->possible($message), true)) {
            $this->client->acknowledgeClick($id, 'Ce bouton ne marche plus.');

            return;
        }
        if ($this->responder->isPast($message, $button[1])) {
            $this->client->acknowledgeClick($id, 'This Saturday is over.');

            return;
        }

        $thanks = $this->responder->apply($message, $button[1], Person::CHANNEL_TELEGRAM);
        $this->em->flush();
        $this->client->acknowledgeClick($id, Reply::label($button[1]));
        $this->write($chat, $thanks);
    }

    /** @param list<array{text: string, address: string}> $links buttons that open a page */
    private function write(string $chat, string $text, array $links = []): void
    {
        if ('' === $text) {
            return;
        }
        try {
            $this->client->send($chat, $text, $links);
        } catch (\Throwable $e) {
            $this->logger->info('Telegram reply not sent: {error}', ['error' => $e->getMessage()]);
        }
    }

    private static function identifier(mixed $value): ?string
    {
        return \is_int($value) || (\is_string($value) && '' !== $value) ? (string) $value : null;
    }

    private static function firstName(Person $person): string
    {
        return $person->getFirstName();
    }
}
