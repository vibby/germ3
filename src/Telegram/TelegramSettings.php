<?php

namespace App\Telegram;

use App\Settings\Settings;

/** Le bot Telegram du planning, saisi dans les paramètres. */
final class TelegramSettings
{
    public function __construct(private readonly Settings $settings)
    {
    }

    /** Jeton donné par @BotFather. */
    public function token(): string
    {
        return $this->settings->read('telegram_jeton') ?? '';
    }

    /** Nom du bot, sans @ (« germ_planning_bot »), lu chez Telegram. */
    public function botName(): string
    {
        return $this->settings->read('telegram_bot') ?? '';
    }

    /** Envoyé par Telegram avec chaque notification, pour prouver qu'elle vient de lui. */
    public function webhookSecret(): string
    {
        return $this->settings->read('telegram_secret_webhook') ?? '';
    }

    public function isConfigured(): bool
    {
        return '' !== $this->token() && '' !== $this->botName() && '' !== $this->webhookSecret();
    }

    /** Lien qui ouvre le bot et lui transmet ce jeton (« /start jeton »). */
    public function startLink(string $token): string
    {
        return sprintf('https://t.me/%s?start=%s', $this->botName(), $token);
    }

    public function save(string $token, string $botName, string $secret): void
    {
        $this->settings->write('telegram_jeton', $token, secret: true);
        $this->settings->write('telegram_bot', $botName);
        $this->settings->write('telegram_secret_webhook', $secret, secret: true);
    }

    public function forget(): void
    {
        foreach (['telegram_jeton', 'telegram_bot', 'telegram_secret_webhook'] as $name) {
            $this->settings->write($name, '');
        }
    }
}
