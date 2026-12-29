<?php

namespace App\Telegram;

use App\Entity\MessageRecu;
use App\Entity\Personne;
use App\Repository\MessageRecuRepository;
use App\Messagerie\Repondeur;
use App\Messagerie\Reponse;
use App\Repository\MessageWhatsappRepository;
use App\Repository\PersonneRepository;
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
final class ReceptionTelegram
{
    public const INCONNU = 'Je ne sais pas encore qui tu es : ouvre le lien Telegram reçu de ton responsable de planning.';

    public function __construct(
        private readonly PersonneRepository $personnes,
        private readonly MessageWhatsappRepository $messages,
        private readonly MessageRecuRepository $recus,
        private readonly Repondeur $repondeur,
        private readonly ClientTelegram $client,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly LoggerInterface $logger,
        private readonly \App\Messagerie\EspacePersonnel $espace,
    ) {
    }

    /** @param array<mixed> $notification une « Update » de Telegram */
    public function traiter(array $notification): void
    {
        if (\is_array($notification['callback_query'] ?? null)) {
            $this->clic($notification['callback_query']);
        } elseif (\is_array($notification['message'] ?? null)) {
            $this->message($notification['message']);
        }
    }

    /** @param array<mixed> $message */
    private function message(array $message): void
    {
        $chat = self::identifiant($message['chat']['id'] ?? null);
        $texte = \is_string($message['text'] ?? null) ? trim($message['text']) : '';
        // Les groupes ne sont pas des conversations avec une personne.
        if (null === $chat || 'private' !== ($message['chat']['type'] ?? null)) {
            return;
        }

        if (1 === preg_match('#^/start(?:@\w+)?(?:\s+(\S+))?$#', $texte, $m)) {
            $this->demarrer($chat, $m[1] ?? '');
        } elseif (1 === preg_match('#^/stop(?:@\w+)?$#', $texte)) {
            foreach ($this->personnes->findBy(['telegramChat' => $chat]) as $personne) {
                $personne->delierTelegram();
            }
            $this->em->flush();
            $this->ecrire($chat, 'C’est noté : tu ne recevras plus les messages du planning ici. Préviens ton responsable pour les recevoir autrement.');
        } elseif ('' !== $texte) {
            $this->garder($chat, $message, $texte);
        }
    }

    /** @param array<mixed> $message */
    private function garder(string $chat, array $message, string $texte): void
    {
        $personne = $this->personnes->findOneBy(['telegramChat' => $chat]);
        if (null === $personne) {
            $this->ecrire($chat, self::INCONNU);

            return;
        }
        // Telegram renvoie la notification s'il n'a pas eu de réponse à temps.
        $identifiant = sprintf('telegram:%s:%s', $chat, self::identifiant($message['message_id'] ?? null) ?? bin2hex(random_bytes(8)));
        if (null !== $this->recus->findOneBy(['identifiant' => $identifiant])) {
            return;
        }
        $nom = trim(implode(' ', array_filter([$message['from']['first_name'] ?? null, $message['from']['last_name'] ?? null], 'is_string')));
        $envoyeLe = \is_int($message['date'] ?? null) ? (new \DateTimeImmutable())->setTimestamp($message['date']) : $this->horloge->now();
        $this->em->persist(MessageRecu::parTelegram($identifiant, $personne, mb_substr($nom, 0, 255), $texte, $envoyeLe));
        $this->em->flush();
        // Le bot ne sait pas répondre : il donne les liens vers les réglages et les prochains services.
        $reponse = $this->espace->reponse($personne);
        if (null !== $reponse) {
            $this->ecrire($chat, $reponse['texte'], $reponse['liens']);
        }
    }

    private function demarrer(string $chat, string $jeton): void
    {
        $maintenant = $this->horloge->now();
        $personne = '' === $jeton ? null : $this->personnes->findOneBy(['telegramJeton' => hash('sha256', $jeton)]);
        if (null === $personne || !$personne->jetonTelegramValable($jeton, $maintenant)) {
            $deja = $this->personnes->findOneBy(['telegramChat' => $chat]);
            $this->ecrire($chat, null !== $deja
                ? sprintf('Bonjour %s ! Tu reçois déjà ici les messages du planning.', self::prenom($deja))
                : 'Ce lien ne marche plus, ou il est incomplet. Demande un nouveau lien à ton responsable de planning.');

            return;
        }
        $personne->relierTelegram($chat, $maintenant);
        $personne->choisirCanal(Personne::CANAL_TELEGRAM);
        $this->em->flush();
        $this->ecrire($chat, sprintf('Bonjour %s, c’est Onésime, l’assistant du planning. C’est noté : tu recevras ici les rappels et les messages du planning. Écris /stop pour ne plus les recevoir.', self::prenom($personne)));
    }

    /** @param array<mixed> $clic */
    private function clic(array $clic): void
    {
        $id = self::identifiant($clic['id'] ?? null);
        $chat = self::identifiant($clic['from']['id'] ?? null);
        $bouton = Reponse::lireLeBouton(\is_string($clic['data'] ?? null) ? $clic['data'] : '');
        if (null === $id || null === $chat) {
            return;
        }
        $message = null === $bouton ? null : $this->messages->parJetonDeReponse($bouton[0]);
        // Le bouton doit venir de la conversation de la personne à qui le message a été envoyé.
        if (null === $message || $message->getPersonne()->getTelegramChat() !== $chat
            || !\in_array($bouton[1], $this->repondeur->possibles($message), true)) {
            $this->client->accuserLeClic($id, 'Ce bouton ne marche plus.');

            return;
        }
        if ($this->repondeur->estPasse($message, $bouton[1])) {
            $this->client->accuserLeClic($id, 'Ce samedi est passé.');

            return;
        }

        $merci = $this->repondeur->appliquer($message, $bouton[1], Personne::CANAL_TELEGRAM);
        $this->em->flush();
        $this->client->accuserLeClic($id, Reponse::libelle($bouton[1]));
        $this->ecrire($chat, $merci);
    }

    /** @param list<array{texte: string, adresse: string}> $liens boutons qui ouvrent une page */
    private function ecrire(string $chat, string $texte, array $liens = []): void
    {
        if ('' === $texte) {
            return;
        }
        try {
            $this->client->envoyer($chat, $texte, $liens);
        } catch (\Throwable $e) {
            $this->logger->info('Réponse Telegram non envoyée : {erreur}', ['erreur' => $e->getMessage()]);
        }
    }

    private static function identifiant(mixed $valeur): ?string
    {
        return \is_int($valeur) || (\is_string($valeur) && '' !== $valeur) ? (string) $valeur : null;
    }

    private static function prenom(Personne $personne): string
    {
        return mb_convert_case($personne->getNom(), \MB_CASE_TITLE);
    }
}
