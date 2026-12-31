<?php

namespace App\Telegram;

use App\Whatsapp\SendRefused;

/** API Bot de Telegram. Les tests le remplacent par un faux. */
interface TelegramClient
{
    /**
     * Le nom du bot de ce jeton (getMe), sans @.
     *
     * @throws SendRefused
     */
    public function botName(string $jeton): string;

    /**
     * Demande à Telegram d'envoyer les messages du bot à cette adresse (setWebhook).
     *
     * @throws SendRefused
     */
    public function enableReception(string $jeton, string $adresse, string $secret): void;

    /**
     * @param list<array{texte: string, reponse?: string, adresse?: string}> $boutons
     *        sous le message : « reponse » revient par la notification d'un clic, « adresse » ouvre un lien
     *
     * @return string identifiant du message chez Telegram
     *
     * @throws SendRefused
     */
    public function send(string $chat, string $texte, array $boutons = []): string;

    /** Accuse réception d'un clic sur un bouton ; une panne est sans gravité. */
    public function acknowledgeClick(string $idClic, string $texte): void;
}
