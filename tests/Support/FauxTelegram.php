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
    public array $clics = [];

    /** @var list<array{string, string}> adresse, secret */
    public array $webhooks = [];

    public function botName(string $jeton): string
    {
        return 'mauvais' === $jeton ? throw new SendRefused('Telegram refuse ce jeton : recopiez celui donné par @BotFather.') : 'germ_essai_bot';
    }

    public function enableReception(string $jeton, string $adresse, string $secret): void
    {
        $this->webhooks[] = [$adresse, $secret];
    }

    public function send(string $chat, string $texte, array $boutons = []): string
    {
        $this->messages[] = [$chat, $texte, $boutons];

        return (string) \count($this->messages);
    }

    public function acknowledgeClick(string $idClic, string $texte): void
    {
        $this->clics[] = [$idClic, $texte];
    }

    public function vider(): void
    {
        $this->messages = $this->clics = $this->webhooks = [];
    }
}
