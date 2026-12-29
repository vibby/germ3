<?php

namespace App\Telegram;

use App\Entity\Personne;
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
 * - « /stop » : la conversation est déliée. Un autre texte n'est pas lu.
 */
final class ReceptionTelegram
{
    public const NE_LIT_PAS = 'Je ne lis pas les messages écrits : utilise les boutons sous mes messages. Pour autre chose, contacte ton responsable de planning.';

    public function __construct(
        private readonly PersonneRepository $personnes,
        private readonly MessageWhatsappRepository $messages,
        private readonly Repondeur $repondeur,
        private readonly ClientTelegram $client,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly LoggerInterface $logger,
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
        } else {
            $this->ecrire($chat, self::NE_LIT_PAS);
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

        $merci = $this->repondeur->appliquer($message, $bouton[1], 'réponse Telegram');
        $this->em->flush();
        $this->client->accuserLeClic($id, Reponse::libelle($bouton[1]));
        $this->ecrire($chat, $merci);
    }

    private function ecrire(string $chat, string $texte): void
    {
        if ('' === $texte) {
            return;
        }
        try {
            $this->client->envoyer($chat, $texte);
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
