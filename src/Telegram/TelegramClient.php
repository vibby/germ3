<?php

namespace App\Telegram;

use App\Whatsapp\SendRefused;

/** Telegram Bot API. The tests replace it with a fake. */
interface TelegramClient
{
    /**
     * The name of this token's bot (getMe), without @.
     *
     * @throws SendRefused
     */
    public function botName(string $token): string;

    /**
     * Asks Telegram to send the bot's messages to this address (setWebhook).
     *
     * @throws SendRefused
     */
    public function enableReception(string $token, string $address, string $secret): void;

    /**
     * @param list<array{text: string, response?: string, address?: string}> $buttons
     *                                                                                under the message: "response" comes back in the notification of a click, "address" opens a link
     *
     * @return string the message's id at Telegram
     *
     * @throws SendRefused
     */
    public function send(string $chat, string $text, array $buttons = []): string;

    /** Acknowledges a click on a button; a failure is harmless. */
    public function acknowledgeClick(string $clickId, string $text): void;
}
