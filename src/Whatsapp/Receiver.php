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
        foreach (self::listReply($notification, 'entry') as $entree) {
            foreach (self::listReply($entree, 'changes') as $changement) {
                $valeur = $changement['value'] ?? null;
                if ('messages' !== ($changement['field'] ?? null) || !\is_array($valeur)) {
                    continue;
                }
                foreach (self::listReply($valeur, 'messages') as $message) {
                    $id = self::textOrNull($message['id'] ?? null);
                    if (null === $id || null !== $this->received->findOneBy(['externalId' => $id])) {
                        continue;
                    }
                    $recu = $this->message($id, $message, self::listReply($valeur, 'contacts'));
                    $this->em->persist($recu);
                    // Un par un : le suivant peut être un doublon ou une autre réponse.
                    $this->em->flush();
                    if (null !== $this->quotedRequest) {
                        try {
                            $this->replacements->answer($recu, $this->quotedRequest);
                        } catch (\Throwable $e) {
                            $this->logger->warning('Réponse à une demande de remplacement non traitée : {erreur}', ['erreur' => $e->getMessage()]);
                        }
                    }
                    // Une réaction (emoji posé sur un message) n'appelle pas de réponse.
                    if ('reaction' !== ($message['type'] ?? null) && null === $this->quotedRequest) {
                        $this->sendLinks($recu);
                    }
                }
                foreach (self::listReply($valeur, 'statuses') as $statut) {
                    $this->track($statut);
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
        $brut = $message['from'] ?? null;
        $numero = \is_string($brut) && preg_match('/^\d{5,15}$/', $brut) ? '+'.$brut : null;
        $expediteur = self::textOrNull($message['from_user_id'] ?? null);
        $nom = '';
        foreach ($contacts as $contact) {
            $memeNumero = null !== $numero && ($contact['wa_id'] ?? null) === $brut;
            if ($memeNumero || (null !== $expediteur && ($contact['user_id'] ?? null) === $expediteur)) {
                $nom = self::textOrNull($contact['profile']['name'] ?? null) ?? self::textOrNull($contact['profile']['username'] ?? null) ?? '';
                break;
            }
        }
        $secondes = $message['timestamp'] ?? null;
        $date = (new \DateTimeImmutable())->setTimestamp(is_numeric($secondes) ? (int) $secondes : time());

        // Le rappel cité dit qui répond, même si un numéro est partagé ou absent.
        $cite = self::textOrNull($message['context']['id'] ?? null);
        $rappel = null === $cite ? null : $this->sent->findOneBy(['externalId' => $cite]);
        $personne = $rappel?->getPerson() ?? $this->person($numero, $expediteur);
        // Réponse au message des services du trimestre : « Tout est bon » confirme ses places.
        $services = \App\Entity\SentMessage::SUBJECT_SERVICES === $rappel?->getSubject() ? $rappel : null;
        // Réponse à un message qui n'est pas un rappel (lien des disponibilités) : rien à confirmer.
        if (null !== $rappel?->getSubject()) {
            $rappel = $cite = null;
        }

        $recu = new \App\Entity\ReceivedMessage($id, $personne, $numero, $expediteur, $nom, self::content($message), $date);
        $this->quotedRequest = null !== $rappel?->getRequest() ? $rappel : null;
        if (null !== $services) {
            $this->replies->allGood($recu, $services);
        } elseif (null === $this->quotedRequest) {
            $this->replies->handle($recu, null !== $cite, $rappel);
        }

        return $recu;
    }

    /**
     * Un message (texte, photo, vocal…) qui n'est pas une réponse comprise : le
     * bot ne sait pas répondre, il envoie le message générique avec les liens
     * vers les réglages et les prochains services.
     */
    private function sendLinks(\App\Entity\ReceivedMessage $recu): void
    {
        $personne = $recu->getPerson();
        if (null === $personne || null === $recu->getPhone() || null !== $recu->getReply() || Replies::isShortReply($recu->getText())) {
            return;
        }
        try {
            $reponse = $this->personalSpace->response($personne);
            if (null !== $reponse) {
                // Réponse dans les 24 heures qui suivent son message : un texte libre est permis.
                $this->client->sendText($recu->getPhone(), PersonalSpace::asText($reponse));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Liens personnels non envoyés par WhatsApp : {erreur}', ['erreur' => $e->getMessage()]);
        }
    }

    /** Par son numéro ou, s'il manque, d'après ses messages précédents. */
    private function person(?string $numero, ?string $expediteur): ?\App\Entity\Person
    {
        $personne = null === $numero ? null : $this->people->findOneBy(['phone' => $numero]);
        if (null === $personne && null === $numero && null !== $expediteur) {
            foreach ($this->received->findBy(['sender' => $expediteur], ['id' => 'DESC']) as $precedent) {
                if (null !== $precedent->getPerson()) {
                    return $precedent->getPerson();
                }
            }
        }

        return $personne;
    }

    /** @param array<mixed> $message */
    private static function content(array $message): string
    {
        $type = \is_string($message['type'] ?? null) ? $message['type'] : '';
        $detail = \is_array($message[$type] ?? null) ? $message[$type] : [];
        $texte = match ($type) {
            'text' => $detail['body'] ?? null,
            'button' => $detail['text'] ?? null,
            'interactive' => $detail['button_reply']['title'] ?? $detail['list_reply']['title'] ?? null,
            'reaction' => $detail['emoji'] ?? null,
            default => $detail['caption'] ?? null,
        };
        $texte = \is_string($texte) ? $texte : '';
        if (\in_array($type, ['text', 'button', 'interactive'], true) && '' !== $texte) {
            return $texte;
        }

        return trim(sprintf('[%s] %s', self::NO_TEXT[$type] ?? 'message non lisible ici', $texte));
    }

    /** @param array<mixed> $statut */
    private function track(array $statut): void
    {
        $id = self::textOrNull($statut['id'] ?? null);
        $envoye = null === $id ? null : $this->sent->findOneBy(['externalId' => $id]);
        if (null === $envoye || !\is_string($statut['status'] ?? null)) {
            return;
        }
        $erreur = self::listReply($statut, 'errors')[0] ?? [];
        $detail = $erreur['error_data']['details'] ?? $erreur['title'] ?? null;
        $code = $erreur['code'] ?? null;
        $envoye->track($statut['status'], sprintf(
            'Non remis : %s (code %s).',
            \is_string($detail) ? rtrim($detail, '.') : 'raison inconnue',
            \is_scalar($code) ? $code : '?',
        ));
    }

    /**
     * @param array<mixed> $donnees
     *
     * @return list<array<mixed>>
     */
    private static function listReply(array $donnees, string $cle): array
    {
        return \is_array($donnees[$cle] ?? null) ? array_values(array_filter($donnees[$cle], 'is_array')) : [];
    }

    private static function textOrNull(mixed $valeur): ?string
    {
        return \is_string($valeur) && '' !== $valeur ? mb_substr($valeur, 0, 255) : null;
    }
}
