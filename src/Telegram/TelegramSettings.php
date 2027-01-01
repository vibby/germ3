<?php

namespace App\Telegram;

use App\Settings\Settings;

/** The schedule's Telegram bot, entered in the settings. */
final class TelegramSettings
{
    public function __construct(private readonly Settings $settings)
    {
    }

    /** Token given by @BotFather. */
    public function token(): string
    {
        return $this->settings->read('telegram_jeton') ?? '';
    }

    /** Bot name, without @ ("germ_planning_bot"), read from Telegram. */
    public function botName(): string
    {
        return $this->settings->read('telegram_bot') ?? '';
    }

    /** Sent by Telegram with each notification, to prove it comes from it. */
    public function webhookSecret(): string
    {
        return $this->settings->read('telegram_secret_webhook') ?? '';
    }

    public function isConfigured(): bool
    {
        return '' !== $this->token() && '' !== $this->botName() && '' !== $this->webhookSecret();
    }

    /** Link that opens the bot and passes it this token ("/start token"). */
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
