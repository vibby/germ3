<?php

namespace App\Telegram;

use App\Whatsapp\EnvoiRefuse;

/** API Bot de Telegram. Les tests le remplacent par un faux. */
interface ClientTelegram
{
    /**
     * Le nom du bot de ce jeton (getMe), sans @.
     *
     * @throws EnvoiRefuse
     */
    public function nomDuBot(string $jeton): string;

    /**
     * Demande à Telegram d'envoyer les messages du bot à cette adresse (setWebhook).
     *
     * @throws EnvoiRefuse
     */
    public function activerLaReception(string $jeton, string $adresse, string $secret): void;

    /**
     * @param list<array{texte: string, reponse?: string, adresse?: string}> $boutons
     *        sous le message : « reponse » revient par la notification d'un clic, « adresse » ouvre un lien
     *
     * @return string identifiant du message chez Telegram
     *
     * @throws EnvoiRefuse
     */
    public function envoyer(string $chat, string $texte, array $boutons = []): string;

    /** Accuse réception d'un clic sur un bouton ; une panne est sans gravité. */
    public function accuserLeClic(string $idClic, string $texte): void;
}
