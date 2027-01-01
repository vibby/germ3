<?php

namespace App\Messaging\Channels;

use App\Entity\Person;
use App\Messaging\Templates\ChannelStatus;
use App\Messaging\Templates\MessageTemplate;
use App\Telegram\TelegramSettings;
use Symfony\Contracts\Translation\TranslatableInterface;
use function Symfony\Component\Translation\t;

/** Telegram : le texte et les boutons partent tels quels, sans approbation. */
final class TelegramChannel implements MessageChannel
{
    public const MAX_TEXT = 4096;

    public function __construct(private readonly TelegramSettings $settings)
    {
    }

    public function code(): string
    {
        return \App\Entity\Person::CHANNEL_TELEGRAM;
    }

    public function label(): string
    {
        return 'Telegram';
    }

    public function isConfigured(): bool
    {
        return $this->settings->isConfigured();
    }

    public function textError(MessageTemplate $template, string $text): string|TranslatableInterface|null
    {
        return mb_strlen($text) > self::MAX_TEXT ? t('The text exceeds %n% characters.', ['%n%' => self::MAX_TEXT]) : null;
    }

    public function publish(MessageTemplate $template, string $text): string|TranslatableInterface
    {
        return $this->isConfigured() ? 'Telegram: used from now on.' : 'Telegram: will be used once the bot is linked.';
    }

    public function statusIsSlow(MessageTemplate $template): bool
    {
        return false;
    }

    public function status(MessageTemplate $template, string $text): ChannelStatus
    {
        return $this->isConfigured()
            ? new ChannelStatus('ok', 'Used from now on, with the same buttons.')
            : new ChannelStatus('neutral', 'The Telegram bot is not linked.');
    }
}
