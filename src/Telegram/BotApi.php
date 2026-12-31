<?php

namespace App\Telegram;

use App\Whatsapp\EnvoiRefuse;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** https://core.telegram.org/bots/api */
final class BotApi implements ClientTelegram
{
    private const API = 'https://api.telegram.org/bot';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ReglagesTelegram $reglages,
    ) {
    }

    public function nomDuBot(string $jeton): string
    {
        $bot = $this->appeler($jeton, 'getMe', []);
        $nom = $bot['username'] ?? null;

        return \is_string($nom) && '' !== $nom ? $nom : throw new EnvoiRefuse('Telegram n’a pas donné le nom du bot.');
    }

    public function activerLaReception(string $jeton, string $adresse, string $secret): void
    {
        $this->appeler($jeton, 'setWebhook', [
            'url' => $adresse,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'callback_query'],
        ]);
    }

    public function envoyer(string $chat, string $texte, array $boutons = []): string
    {
        $parametres = ['chat_id' => $chat, 'text' => $texte, 'link_preview_options' => ['is_disabled' => true]];
        if ([] !== $boutons) {
            $parametres['reply_markup'] = ['inline_keyboard' => array_map(
                static fn (array $b) => [isset($b['adresse']) ? ['text' => $b['texte'], 'url' => $b['adresse']] : ['text' => $b['texte'], 'callback_data' => $b['reponse'] ?? '']],
                $boutons,
            )];
        }
        $message = $this->appeler($this->reglages->jeton(), 'sendMessage', $parametres);
        $id = $message['message_id'] ?? null;

        return \is_int($id) ? (string) $id : throw new EnvoiRefuse('Telegram n’a pas confirmé l’envoi.');
    }

    public function accuserLeClic(string $idClic, string $texte): void
    {
        try {
            $this->appeler($this->reglages->jeton(), 'answerCallbackQuery', ['callback_query_id' => $idClic, 'text' => mb_substr($texte, 0, 200)]);
        } catch (EnvoiRefuse) {
            // Le bouton reste en attente quelques secondes : rien de grave.
        }
    }

    /**
     * @param array<string, mixed> $parametres
     *
     * @return array<mixed>
     *
     * @throws EnvoiRefuse
     */
    private function appeler(string $jeton, string $methode, array $parametres): array
    {
        if ('' === $jeton) {
            throw new EnvoiRefuse('Telegram n’est pas configuré.');
        }
        try {
            $reponse = $this->httpClient->request('POST', self::API.$jeton.'/'.$methode, ['json' => $parametres, 'timeout' => 15]);
            $donnees = $reponse->toArray(false);
        } catch (ExceptionInterface) {
            throw new EnvoiRefuse('Telegram n’a pas répondu : le message est peut-être parti. Vérifiez avant de le renvoyer.');
        }
        if (true !== ($donnees['ok'] ?? null)) {
            $description = \is_string($donnees['description'] ?? null) ? $donnees['description'] : 'erreur inconnue';
            throw match (true) {
                401 === ($donnees['error_code'] ?? null) => new EnvoiRefuse('Telegram refuse ce jeton : recopiez celui donné par @BotFather.'),
                403 === ($donnees['error_code'] ?? null) => new EnvoiRefuse('La personne a bloqué le bot Telegram : elle doit le rouvrir et appuyer sur « Démarrer ».'),
                default => EnvoiRefuse::traduisible('Refusé par Telegram : %erreur%', ['%erreur%' => $description]),
            };
        }

        return \is_array($donnees['result'] ?? null) ? $donnees['result'] : [];
    }
}
