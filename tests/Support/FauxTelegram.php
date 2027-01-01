<?php

namespace App\Tests\Support;

use App\Telegram\TelegramClient;
use App\Whatsapp\SendRefused;

/** N'envoie rien : garde les messages en mémoire. */
final class FauxTelegram implements TelegramClient
{
    /** @var list<array{string, string, list<array<string, string>>}> conversation, texte, boutons */
    public array $messages = [];

    /** @var list<array{string, string}> */
    public array $clicks = [];

    /** @var list<array{string, string}> adresse, secret */
    public array $webhooks = [];

    public function botName(string $token): string
    {
        return 'mauvais' === $token ? throw new SendRefused('Telegram refuse ce jeton : recopiez celui donné par @BotFather.') : 'germ_essai_bot';
    }

    public function enableReception(string $token, string $address, string $secret): void
    {
        $this->webhooks[] = [$address, $secret];
    }

    public function send(string $chat, string $text, array $buttons = []): string
    {
        $this->messages[] = [$chat, $text, $buttons];

        return (string) \count($this->messages);
    }

    public function acknowledgeClick(string $clickId, string $text): void
    {
        $this->clicks[] = [$clickId, $text];
    }

    public function clearAll(): void
    {
        $this->messages = $this->clicks = $this->webhooks = [];
    }
}
