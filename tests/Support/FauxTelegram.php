<?php

namespace App\Tests\Support;

use App\Telegram\ClientTelegram;
use App\Whatsapp\EnvoiRefuse;

/** N'envoie rien : garde les messages en mémoire. */
final class FauxTelegram implements ClientTelegram
{
    /** @var list<array{string, string, list<array<string, string>>}> conversation, texte, boutons */
    public array $messages = [];

    /** @var list<array{string, string}> */
    public array $clics = [];

    /** @var list<array{string, string}> adresse, secret */
    public array $webhooks = [];

    public function nomDuBot(string $jeton): string
    {
        return 'mauvais' === $jeton ? throw new EnvoiRefuse('Telegram refuse ce jeton : recopiez celui donné par @BotFather.') : 'germ_essai_bot';
    }

    public function activerLaReception(string $jeton, string $adresse, string $secret): void
    {
        $this->webhooks[] = [$adresse, $secret];
    }

    public function envoyer(string $chat, string $texte, array $boutons = []): string
    {
        $this->messages[] = [$chat, $texte, $boutons];

        return (string) \count($this->messages);
    }

    public function accuserLeClic(string $idClic, string $texte): void
    {
        $this->clics[] = [$idClic, $texte];
    }

    public function vider(): void
    {
        $this->messages = $this->clics = $this->webhooks = [];
    }
}
