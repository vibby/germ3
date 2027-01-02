<?php

namespace App\Whatsapp;

use App\Entity\Person;
use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use App\Messaging\PersonalSpace;
use App\Repository\PersonRepository;
use App\Repository\ReceivedMessageRepository;
use App\Repository\SentMessageRepository;
use App\Support\Values;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Records Meta's notifications: messages received and delivery tracking.
 * They may arrive twice or out of order.
 */
final class Receiver
{
    private const NO_TEXT = [
        'image' => 'image', 'video' => 'vidéo', 'audio' => 'message vocal', 'document' => 'document',
        'sticker' => 'autocollant', 'location' => 'position', 'contacts' => 'contact', 'reaction' => 'réaction',
    ];

    public function __construct(
        private readonly ReceivedMessageRepository $received,
        private readonly SentMessageRepository $sent,
        private readonly PersonRepository $people,
        private readonly Replies $replies,
        private readonly EntityManagerInterface $em,
        private readonly WhatsappClient $client,
        private readonly LoggerInterface $logger,
        private readonly Replacements $replacements,
        private readonly PersonalSpace $personalSpace,
        private readonly TemplateEvents $templateEvents,
        private readonly DemoTour $demo,
    ) {
    }

    /** Message of a replacement request that the current message answers. */
    private ?SentMessage $quotedRequest = null;

    /** @param array<mixed> $notification */
    public function record(array $notification): void
    {
        foreach (self::listReply($notification, 'entry') as $entry) {
            foreach (self::listReply($entry, 'changes') as $change) {
                $value = $change['value'] ?? null;
                if ('message_template_status_update' === ($change['field'] ?? null) && \is_array($value)) {
                    $this->templateEvents->record($value);
                    continue;
                }
                if ('messages' !== ($change['field'] ?? null) || !\is_array($value)) {
                    continue;
                }
                foreach (self::listReply($value, 'messages') as $message) {
                    $id = self::textOrNull($message['id'] ?? null);
                    if (null === $id || null !== $this->received->findOneBy(['externalId' => $id])) {
                        continue;
                    }
                    // A button of the demo: the next step is sent, nothing is recorded.
                    $step = DemoTour::tapped($message);
                    if (null !== $step) {
                        $from = $message['from'] ?? null;
                        if (\is_string($from) && preg_match('/^\d{5,15}$/', $from)) {
                            $this->demo->play('+'.$from, $step, $id);
                        }
                        continue;
                    }
                    $received = $this->message($id, $message, self::listReply($value, 'contacts'));
                    $this->em->persist($received);
                    // One by one: the next one may be a duplicate or another answer.
                    $this->em->flush();
                    if (null !== $this->quotedRequest) {
                        try {
                            $this->replacements->answer($received, $this->quotedRequest);
                        } catch (\Throwable $e) {
                            $this->logger->warning('Reply to a replacement request not handled: {error}', ['error' => $e->getMessage()]);
                        }
                    }
                    // A reaction (emoji put on a message) calls for no answer.
                    if ('reaction' !== ($message['type'] ?? null) && null === $this->quotedRequest) {
                        $this->sendLinks($received);
                    }
                }
                foreach (self::listReply($value, 'statuses') as $status) {
                    $this->track($status);
                }
            }
        }
        $this->em->flush();
    }

    /**
     * @param array<mixed>       $message
     * @param list<array<mixed>> $contacts
     */
    private function message(string $id, array $message, array $contacts): ReceivedMessage
    {
        $raw = $message['from'] ?? null;
        $number = \is_string($raw) && preg_match('/^\d{5,15}$/', $raw) ? '+'.$raw : null;
        $sender = self::textOrNull($message['from_user_id'] ?? null);
        $name = '';
        foreach ($contacts as $contact) {
            $sameNumber = null !== $number && ($contact['wa_id'] ?? null) === $raw;
            if ($sameNumber || (null !== $sender && ($contact['user_id'] ?? null) === $sender)) {
                $name = self::textOrNull(Values::at($contact, 'profile', 'name')) ?? self::textOrNull(Values::at($contact, 'profile', 'username')) ?? '';
                break;
            }
        }
        $seconds = $message['timestamp'] ?? null;
        $date = (new \DateTimeImmutable())->setTimestamp(is_numeric($seconds) ? (int) $seconds : time());

        // The quoted reminder says who answers, even if a number is shared or missing.
        $quoted = self::textOrNull(Values::at($message, 'context', 'id'));
        $reminder = null === $quoted ? null : $this->sent->findOneBy(['externalId' => $quoted]);
        $person = $reminder?->getPerson() ?? $this->person($number, $sender);
        // Answer to the quarter's services message: "Tout est bon" confirms their slots.
        $services = SentMessage::SUBJECT_SERVICES === $reminder?->getSubject() ? $reminder : null;
        // Answer to a message that is not a reminder (availability link): nothing to confirm.
        if (null !== $reminder?->getSubject()) {
            $reminder = $quoted = null;
        }

        $received = new ReceivedMessage($id, $person, $number, $sender, $name, self::content($message), $date);
        $this->quotedRequest = null !== $reminder?->getRequest() ? $reminder : null;
        if (null !== $services) {
            $this->replies->allGood($received, $services);
        } elseif (null === $this->quotedRequest) {
            $this->replies->handle($received, null !== $quoted, $reminder);
        }

        return $received;
    }

    /**
     * A message (text, photo, voice…) that is not an understood answer: the
     * bot cannot answer, it sends the generic message with the links to the
     * settings and the next services.
     */
    private function sendLinks(ReceivedMessage $received): void
    {
        $person = $received->getPerson();
        // Someone the schedule does not know: who writes to them, and the offer of a demo.
        if (null === $person && null !== $received->getPhone()) {
            $this->demo->introduce($received->getPhone());

            return;
        }
        if (null === $person || null === $received->getPhone() || null !== $received->getReply() || Replies::isShortReply($received->getText())) {
            return;
        }
        try {
            $response = $this->personalSpace->response($person);
            if (null !== $response) {
                // Answer within the 24 hours after their message: free text is allowed.
                $this->client->sendText($received->getPhone(), PersonalSpace::asText($response));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Personal links not sent by WhatsApp: {error}', ['error' => $e->getMessage()]);
        }
    }

    /** By their number or, if it is missing, from their earlier messages. */
    private function person(?string $number, ?string $sender): ?Person
    {
        $person = null === $number ? null : $this->people->findOneBy(['phone' => $number]);
        if (null === $person && null === $number && null !== $sender) {
            foreach ($this->received->findBy(['sender' => $sender], ['id' => 'DESC']) as $previous) {
                if (null !== $previous->getPerson()) {
                    return $previous->getPerson();
                }
            }
        }

        return $person;
    }

    /** @param array<mixed> $message */
    private static function content(array $message): string
    {
        $type = \is_string($message['type'] ?? null) ? $message['type'] : '';
        $detail = \is_array($message[$type] ?? null) ? $message[$type] : [];
        $text = match ($type) {
            'text' => $detail['body'] ?? null,
            'button' => $detail['text'] ?? null,
            'interactive' => Values::at($detail, 'button_reply', 'title') ?? Values::at($detail, 'list_reply', 'title'),
            'reaction' => $detail['emoji'] ?? null,
            default => $detail['caption'] ?? null,
        };
        $text = \is_string($text) ? $text : '';
        if (\in_array($type, ['text', 'button', 'interactive'], true) && '' !== $text) {
            return $text;
        }

        return trim(sprintf('[%s] %s', self::NO_TEXT[$type] ?? 'message non lisible ici', $text));
    }

    /** @param array<mixed> $status */
    private function track(array $status): void
    {
        $id = self::textOrNull($status['id'] ?? null);
        $sent = null === $id ? null : $this->sent->findOneBy(['externalId' => $id]);
        if (null === $sent || !\is_string($status['status'] ?? null)) {
            return;
        }
        $error = self::listReply($status, 'errors')[0] ?? [];
        $detail = Values::at($error, 'error_data', 'details') ?? Values::at($error, 'title');
        $code = $error['code'] ?? null;
        $sent->track($status['status'], sprintf(
            'Non remis : %s (code %s).',
            \is_string($detail) ? rtrim($detail, '.') : 'raison inconnue',
            \is_scalar($code) ? $code : '?',
        ));
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<array<mixed>>
     */
    private static function listReply(array $data, string $key): array
    {
        return \is_array($data[$key] ?? null) ? array_values(array_filter($data[$key], 'is_array')) : [];
    }

    private static function textOrNull(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? mb_substr($value, 0, 255) : null;
    }
}
