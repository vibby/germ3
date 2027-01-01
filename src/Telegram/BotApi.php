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

    public function botName(string $token): string
    {
        $bot = $this->call($token, 'getMe', []);
        $name = $bot['username'] ?? null;

        return \is_string($name) && '' !== $name ? $name : throw new SendRefused('Telegram did not give the bot’s name.');
    }

    public function enableReception(string $token, string $address, string $secret): void
    {
        $this->call($token, 'setWebhook', [
            'url' => $address,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'callback_query'],
        ]);
    }

    public function send(string $chat, string $text, array $buttons = []): string
    {
        $parameters = ['chat_id' => $chat, 'text' => $text, 'link_preview_options' => ['is_disabled' => true]];
        if ([] !== $buttons) {
            $parameters['reply_markup'] = ['inline_keyboard' => array_map(
                static fn (array $b) => [isset($b['adresse']) ? ['text' => $b['texte'], 'url' => $b['adresse']] : ['text' => $b['texte'], 'callback_data' => $b['reponse'] ?? '']],
                $buttons,
            )];
        }
        $message = $this->call($this->settings->token(), 'sendMessage', $parameters);
        $id = $message['message_id'] ?? null;

        return \is_int($id) ? (string) $id : throw new SendRefused('Telegram did not confirm the sending.');
    }

    public function acknowledgeClick(string $clickId, string $text): void
    {
        try {
            $this->call($this->settings->token(), 'answerCallbackQuery', ['callback_query_id' => $clickId, 'text' => mb_substr($text, 0, 200)]);
        } catch (SendRefused) {
            // Le bouton reste en attente quelques secondes : rien de grave.
        }
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<mixed>
     *
     * @throws SendRefused
     */
    private function call(string $token, string $method, array $parameters): array
    {
        if ('' === $token) {
            throw new SendRefused('Telegram is not configured.');
        }
        try {
            $response = $this->httpClient->request('POST', self::API.$token.'/'.$method, ['json' => $parameters, 'timeout' => 15]);
            $data = $response->toArray(false);
        } catch (ExceptionInterface) {
            throw new SendRefused('Telegram did not answer: the message may have gone. Check before sending it again.');
        }
        if (true !== ($data['ok'] ?? null)) {
            $description = \is_string($data['description'] ?? null) ? $data['description'] : 'erreur inconnue';
            throw match (true) {
                401 === ($data['error_code'] ?? null) => new SendRefused('Telegram refuses this token: copy the one given by @BotFather again.'),
                403 === ($data['error_code'] ?? null) => new SendRefused('La personne a bloqué le bot Telegram : elle doit le rouvrir et appuyer sur « Démarrer ».'),
                default => SendRefused::translatable('Refused by Telegram: %erreur%', ['%erreur%' => $description]),
            };
        }

        return \is_array($data['result'] ?? null) ? $data['result'] : [];
    }
}
