<?php

namespace App\Whatsapp;

use App\Entity\ReceivedMessage;
use App\Messagerie\EspacePersonnel;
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
final class Reception
{
    private const SANS_TEXTE = [
        'image' => 'image', 'video' => 'vidéo', 'audio' => 'message vocal', 'document' => 'document',
        'sticker' => 'autocollant', 'location' => 'position', 'contacts' => 'contact', 'reaction' => 'réaction',
    ];

    public function __construct(
        private readonly \App\Repository\ReceivedMessageRepository $recus,
        private readonly \App\Repository\SentMessageRepository $envoyes,
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly Reponses $reponses,
        private readonly EntityManagerInterface $em,
        private readonly ClientWhatsapp $client,
        private readonly LoggerInterface $logger,
        private readonly Remplacements $remplacements,
        private readonly EspacePersonnel $espace,
    ) {
    }

    /** Message d'une demande de remplacement auquel répond le message en cours. */
    private ?\App\Entity\SentMessage $demandeCitee = null;

    /** @param array<mixed> $notification */
    public function enregistrer(array $notification): void
    {
        foreach (self::liste($notification, 'entry') as $entree) {
            foreach (self::liste($entree, 'changes') as $changement) {
                $valeur = $changement['value'] ?? null;
                if ('messages' !== ($changement['field'] ?? null) || !\is_array($valeur)) {
                    continue;
                }
                foreach (self::liste($valeur, 'messages') as $message) {
                    $id = self::texteOuNull($message['id'] ?? null);
                    if (null === $id || null !== $this->recus->findOneBy(['externalId' => $id])) {
                        continue;
                    }
                    $recu = $this->message($id, $message, self::liste($valeur, 'contacts'));
                    $this->em->persist($recu);
                    // Un par un : le suivant peut être un doublon ou une autre réponse.
                    $this->em->flush();
                    if (null !== $this->demandeCitee) {
                        try {
                            $this->remplacements->repondre($recu, $this->demandeCitee);
                        } catch (\Throwable $e) {
                            $this->logger->warning('Réponse à une demande de remplacement non traitée : {erreur}', ['erreur' => $e->getMessage()]);
                        }
                    }
                    // Une réaction (emoji posé sur un message) n'appelle pas de réponse.
                    if ('reaction' !== ($message['type'] ?? null) && null === $this->demandeCitee) {
                        $this->envoyerLesLiens($recu);
                    }
                }
                foreach (self::liste($valeur, 'statuses') as $statut) {
                    $this->suivre($statut);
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
        $expediteur = self::texteOuNull($message['from_user_id'] ?? null);
        $nom = '';
        foreach ($contacts as $contact) {
            $memeNumero = null !== $numero && ($contact['wa_id'] ?? null) === $brut;
            if ($memeNumero || (null !== $expediteur && ($contact['user_id'] ?? null) === $expediteur)) {
                $nom = self::texteOuNull($contact['profile']['name'] ?? null) ?? self::texteOuNull($contact['profile']['username'] ?? null) ?? '';
                break;
            }
        }
        $secondes = $message['timestamp'] ?? null;
        $date = (new \DateTimeImmutable())->setTimestamp(is_numeric($secondes) ? (int) $secondes : time());

        // Le rappel cité dit qui répond, même si un numéro est partagé ou absent.
        $cite = self::texteOuNull($message['context']['id'] ?? null);
        $rappel = null === $cite ? null : $this->envoyes->findOneBy(['externalId' => $cite]);
        $personne = $rappel?->getPerson() ?? $this->personne($numero, $expediteur);
        // Réponse au message des services du trimestre : « Tout est bon » confirme ses places.
        $services = \App\Entity\SentMessage::SUBJECT_SERVICES === $rappel?->getSubject() ? $rappel : null;
        // Réponse à un message qui n'est pas un rappel (lien des disponibilités) : rien à confirmer.
        if (null !== $rappel?->getSubject()) {
            $rappel = $cite = null;
        }

        $recu = new \App\Entity\ReceivedMessage($id, $personne, $numero, $expediteur, $nom, self::contenu($message), $date);
        $this->demandeCitee = null !== $rappel?->getRequest() ? $rappel : null;
        if (null !== $services) {
            $this->reponses->toutEstBon($recu, $services);
        } elseif (null === $this->demandeCitee) {
            $this->reponses->traiter($recu, null !== $cite, $rappel);
        }

        return $recu;
    }

    /**
     * Un message (texte, photo, vocal…) qui n'est pas une réponse comprise : le
     * bot ne sait pas répondre, il envoie le message générique avec les liens
     * vers les réglages et les prochains services.
     */
    private function envoyerLesLiens(\App\Entity\ReceivedMessage $recu): void
    {
        $personne = $recu->getPerson();
        if (null === $personne || null === $recu->getPhone() || null !== $recu->getReply() || Reponses::estUneReponseCourte($recu->getText())) {
            return;
        }
        try {
            $reponse = $this->espace->reponse($personne);
            if (null !== $reponse) {
                // Réponse dans les 24 heures qui suivent son message : un texte libre est permis.
                $this->client->envoyerTexte($recu->getPhone(), EspacePersonnel::enTexte($reponse));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Liens personnels non envoyés par WhatsApp : {erreur}', ['erreur' => $e->getMessage()]);
        }
    }

    /** Par son numéro ou, s'il manque, d'après ses messages précédents. */
    private function personne(?string $numero, ?string $expediteur): ?\App\Entity\Person
    {
        $personne = null === $numero ? null : $this->personnes->findOneBy(['phone' => $numero]);
        if (null === $personne && null === $numero && null !== $expediteur) {
            foreach ($this->recus->findBy(['sender' => $expediteur], ['id' => 'DESC']) as $precedent) {
                if (null !== $precedent->getPerson()) {
                    return $precedent->getPerson();
                }
            }
        }

        return $personne;
    }

    /** @param array<mixed> $message */
    private static function contenu(array $message): string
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

        return trim(sprintf('[%s] %s', self::SANS_TEXTE[$type] ?? 'message non lisible ici', $texte));
    }

    /** @param array<mixed> $statut */
    private function suivre(array $statut): void
    {
        $id = self::texteOuNull($statut['id'] ?? null);
        $envoye = null === $id ? null : $this->envoyes->findOneBy(['externalId' => $id]);
        if (null === $envoye || !\is_string($statut['status'] ?? null)) {
            return;
        }
        $erreur = self::liste($statut, 'errors')[0] ?? [];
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
    private static function liste(array $donnees, string $cle): array
    {
        return \is_array($donnees[$cle] ?? null) ? array_values(array_filter($donnees[$cle], 'is_array')) : [];
    }

    private static function texteOuNull(mixed $valeur): ?string
    {
        return \is_string($valeur) && '' !== $valeur ? mb_substr($valeur, 0, 255) : null;
    }
}
