<?php

namespace App\Telegram;

use App\Whatsapp\SendRefused;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** https://core.telegram.org/bots/api */
final class BotApi implements TelegramClient
{
    private const API = 'https://api.telegram.org/bot';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly TelegramSettings $settings,
    ) {
    }

    public function botName(string $jeton): string
    {
        $bot = $this->call($jeton, 'getMe', []);
        $nom = $bot['username'] ?? null;

        return \is_string($nom) && '' !== $nom ? $nom : throw new SendRefused('Telegram did not give the bot’s name.');
    }

    public function enableReception(string $jeton, string $adresse, string $secret): void
    {
        $this->call($jeton, 'setWebhook', [
            'url' => $adresse,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'callback_query'],
        ]);
    }

    public function send(string $chat, string $texte, array $boutons = []): string
    {
        $parametres = ['chat_id' => $chat, 'text' => $texte, 'link_preview_options' => ['is_disabled' => true]];
        if ([] !== $boutons) {
            $parametres['reply_markup'] = ['inline_keyboard' => array_map(
                static fn (array $b) => [isset($b['adresse']) ? ['text' => $b['texte'], 'url' => $b['adresse']] : ['text' => $b['texte'], 'callback_data' => $b['reponse'] ?? '']],
                $boutons,
            )];
        }
        $message = $this->call($this->settings->token(), 'sendMessage', $parametres);
        $id = $message['message_id'] ?? null;

        return \is_int($id) ? (string) $id : throw new SendRefused('Telegram did not confirm the sending.');
    }

    public function acknowledgeClick(string $idClic, string $texte): void
    {
        try {
            $this->call($this->settings->token(), 'answerCallbackQuery', ['callback_query_id' => $idClic, 'text' => mb_substr($texte, 0, 200)]);
        } catch (SendRefused) {
            // Le bouton reste en attente quelques secondes : rien de grave.
        }
    }

    /**
     * @param array<string, mixed> $parametres
     *
     * @return array<mixed>
     *
     * @throws SendRefused
     */
    private function call(string $jeton, string $methode, array $parametres): array
    {
        if ('' === $jeton) {
            throw new SendRefused('Telegram is not configured.');
        }
        try {
            $reponse = $this->httpClient->request('POST', self::API.$jeton.'/'.$methode, ['json' => $parametres, 'timeout' => 15]);
            $donnees = $reponse->toArray(false);
        } catch (ExceptionInterface) {
            throw new SendRefused('Telegram did not answer: the message may have gone. Check before sending it again.');
        }
        if (true !== ($donnees['ok'] ?? null)) {
            $description = \is_string($donnees['description'] ?? null) ? $donnees['description'] : 'erreur inconnue';
            throw match (true) {
                401 === ($donnees['error_code'] ?? null) => new SendRefused('Telegram refuses this token: copy the one given by @BotFather again.'),
                403 === ($donnees['error_code'] ?? null) => new SendRefused('La personne a bloqué le bot Telegram : elle doit le rouvrir et appuyer sur « Démarrer ».'),
                default => SendRefused::translatable('Refused by Telegram: %erreur%', ['%erreur%' => $description]),
            };
        }

        return \is_array($donnees['result'] ?? null) ? $donnees['result'] : [];
    }
}
