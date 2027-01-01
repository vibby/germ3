<?php

namespace App\Messaging\Channels;

use App\Messaging\Templates\ChannelStatus;
use App\Messaging\Templates\MessageTemplate;
use App\Whatsapp\SendRefused;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A way of sending the schedule's messages (WhatsApp, e-mail, Telegram…).
 *
 * To add one: a class that implements this interface (it is picked up on its
 * own), its preview in templates/settings/messages/preview/<code>.html.twig,
 * the channel in Person::CHANNELS and the sending in Messenger.
 */
#[AutoconfigureTag(self::TAG)]
interface MessageChannel
{
    public const TAG = 'app.canal_de_messages';

    /** The same code as in Person::CHANNELS. */
    public function code(): string;

    public function label(): string;

    public function isConfigured(): bool;

    /** What this channel would refuse in this text, or null. Checked even if it is not configured. */
    public function textError(MessageTemplate $template, string $text): string|TranslatableInterface|null;

    /**
     * After the text is saved: makes it usable on this channel.
     *
     * @return string|TranslatableInterface what happened, in one sentence, translated when displayed
     *
     * @throws SendRefused the text is saved, but this channel could not take it
     */
    public function publish(MessageTemplate $template, string $text): string|TranslatableInterface;

    /** The state queries a slow service (Meta): it is then loaded after the page. */
    public function statusIsSlow(MessageTemplate $template): bool;

    public function status(MessageTemplate $template, string $text): ChannelStatus;
}
