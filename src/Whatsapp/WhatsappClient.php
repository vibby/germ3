<?php

namespace App\Whatsapp;

/** Sending WhatsApp messages. The tests replace it with a fake. */
interface WhatsappClient
{
    /**
     * Sends a message template approved by Meta.
     *
     * @param string       $number     international format, "+33…"
     * @param list<string> $parameters values of {{1}}, {{2}}…
     * @param ?string      $linkEnd    end of the link button's address, for a template that has one
     *
     * @return string the message's id at Meta
     *
     * @throws SendRefused
     */
    public function sendTemplate(string $number, string $template, string $language, array $parameters, ?string $linkEnd = null): string;

    /**
     * Sends free text. Meta only accepts it within the 24 hours after the
     * person's last message.
     *
     * @param string $number international format, "+33…"
     *
     * @return string the message's id at Meta
     *
     * @throws SendRefused
     */
    public function sendText(string $number, string $text): string;

    /**
     * Free text with up to three reply buttons and, above it, an image
     * (JPEG or PNG, at a public address). Like free text, only within the 24
     * hours after a message from the person.
     *
     * @param string                $number  international format, "+33…"
     * @param array<string, string> $buttons id sent back when it is tapped => text (20 characters at most)
     *
     * @return string the message's id at Meta
     *
     * @throws SendRefused
     */
    public function sendButtons(string $number, string $text, array $buttons, ?string $image = null): string;

    /**
     * The sending number at Meta, with the state of its display name.
     *
     * @throws SendRefused
     */
    public function readNumber(): WhatsappNumber;

    /**
     * The template with this name at Meta, or null if it does not exist.
     *
     * @throws SendRefused
     */
    public function readTemplate(string $template, string $language): ?WhatsappTemplate;

    /**
     * Every language of the template with this name at Meta, in one call.
     *
     * @return array<string, WhatsappTemplate> by Meta language code (fr, en, pt_PT…)
     *
     * @throws SendRefused
     */
    public function readTemplates(string $template): array;

    /**
     * Creates the template (without an id) or replaces all its content, and submits it to Meta.
     *
     * @param list<string>                                           $examples example values of {{1}}, {{2}}…
     * @param list<string>                                           $buttons  "quick reply" buttons
     * @param ?array{text: string, address: string, example: string} $link     link button; the address ends with {{1}}
     *
     * @throws SendRefused
     */
    public function submitTemplate(?string $id, string $template, string $language, string $text, array $examples, array $buttons, ?array $link = null): void;
}
