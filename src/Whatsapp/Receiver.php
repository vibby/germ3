<?php

namespace App\Whatsapp;

use App\Entity\ReceivedMessage;
use App\Messaging\PersonalSpace;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Repository\ReceivedMessageRepository;
use App\Repository\SentMessageRepository;
use App\Repository\PersonRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Enregistre les notifications de Meta : messages reçus et suivi des envois.
 * Elles peuvent arriver en double ou dans le désordre.
 */
final class Receiver
{
    private const NO_TEXT = [
        'image' => 'image', 'video' => 'vidéo', 'audio' => 'message vocal', 'document' => 'document',
        'sticker' => 'autocollant', 'location' => 'position', 'contacts' => 'contact', 'reaction' => 'réaction',
    ];

    public function __construct(
        private readonly \App\Repository\ReceivedMessageRepository $received,
        private readonly \App\Repository\SentMessageRepository $sent,
        private readonly \App\Repository\PersonRepository $people,
        private readonly Replies $replies,
        private readonly EntityManagerInterface $em,
        private readonly WhatsappClient $client,
        private readonly LoggerInterface $logger,
        private readonly Replacements $replacements,
        private readonly PersonalSpace $personalSpace,
    ) {
    }

    /** Message d'une demande de remplacement auquel répond le message en cours. */
    private ?\App\Entity\SentMessage $quotedRequest = null;

    /** @param array<mixed> $notification */
    public function record(array $notification): void
    {
        foreach (self::listReply($notification, 'entry') as $entry) {
            foreach (self::listReply($entry, 'changes') as $change) {
                $value = $change['value'] ?? null;
                if ('messages' !== ($change['field'] ?? null) || !\is_array($value)) {
                    continue;
                }
                foreach (self::listReply($value, 'messages') as $message) {
                    $id = self::textOrNull($message['id'] ?? null);
                    if (null === $id || null !== $this->received->findOneBy(['externalId' => $id])) {
                        continue;
                    }
                    $received = $this->message($id, $message, self::listReply($value, 'contacts'));
                    $this->em->persist($received);
                    // Un par un : le suivant peut être un doublon ou une autre réponse.
                    $this->em->flush();
                    if (null !== $this->quotedRequest) {
                        try {
                            $this->replacements->answer($received, $this->quotedRequest);
                        } catch (\Throwable $e) {
                            $this->logger->warning('Réponse à une demande de remplacement non traitée : {erreur}', ['erreur' => $e->getMessage()]);
                        }
                    }
                    // Une réaction (emoji posé sur un message) n'appelle pas de réponse.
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
    private function message(string $id, array $message, array $contacts): \App\Entity\ReceivedMessage
    {
        $raw = $message['from'] ?? null;
        $number = \is_string($raw) && preg_match('/^\d{5,15}$/', $raw) ? '+'.$raw : null;
        $sender = self::textOrNull($message['from_user_id'] ?? null);
        $name = '';
        foreach ($contacts as $contact) {
            $sameNumber = null !== $number && ($contact['wa_id'] ?? null) === $raw;
            if ($sameNumber || (null !== $sender && ($contact['user_id'] ?? null) === $sender)) {
                $name = self::textOrNull($contact['profile']['name'] ?? null) ?? self::textOrNull($contact['profile']['username'] ?? null) ?? '';
                break;
            }
        }
        $seconds = $message['timestamp'] ?? null;
        $date = (new \DateTimeImmutable())->setTimestamp(is_numeric($seconds) ? (int) $seconds : time());

        // Le rappel cité dit qui répond, même si un numéro est partagé ou absent.
        $quoted = self::textOrNull($message['context']['id'] ?? null);
        $reminder = null === $quoted ? null : $this->sent->findOneBy(['externalId' => $quoted]);
        $person = $reminder?->getPerson() ?? $this->person($number, $sender);
        // Réponse au message des services du trimestre : « Tout est bon » confirme ses places.
        $services = \App\Entity\SentMessage::SUBJECT_SERVICES === $reminder?->getSubject() ? $reminder : null;
        // Réponse à un message qui n'est pas un rappel (lien des disponibilités) : rien à confirmer.
        if (null !== $reminder?->getSubject()) {
            $reminder = $quoted = null;
        }

        $received = new \App\Entity\ReceivedMessage($id, $person, $number, $sender, $name, self::content($message), $date);
        $this->quotedRequest = null !== $reminder?->getRequest() ? $reminder : null;
        if (null !== $services) {
            $this->replies->allGood($received, $services);
        } elseif (null === $this->quotedRequest) {
            $this->replies->handle($received, null !== $quoted, $reminder);
        }

        return $received;
    }

    /**
     * Un message (texte, photo, vocal…) qui n'est pas une réponse comprise : le
     * bot ne sait pas répondre, il envoie le message générique avec les liens
     * vers les réglages et les prochains services.
     */
    private function sendLinks(\App\Entity\ReceivedMessage $received): void
    {
        $person = $received->getPerson();
        if (null === $person || null === $received->getPhone() || null !== $received->getReply() || Replies::isShortReply($received->getText())) {
            return;
        }
        try {
            $response = $this->personalSpace->response($person);
            if (null !== $response) {
                // Réponse dans les 24 heures qui suivent son message : un texte libre est permis.
                $this->client->sendText($received->getPhone(), PersonalSpace::asText($response));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Liens personnels non envoyés par WhatsApp : {erreur}', ['erreur' => $e->getMessage()]);
        }
    }

    /** Par son numéro ou, s'il manque, d'après ses messages précédents. */
    private function person(?string $number, ?string $sender): ?\App\Entity\Person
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
            'interactive' => $detail['button_reply']['title'] ?? $detail['list_reply']['title'] ?? null,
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
        $detail = $error['error_data']['details'] ?? $error['title'] ?? null;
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
