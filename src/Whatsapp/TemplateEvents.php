<?php

namespace App\Whatsapp;

use App\Messaging\MessageLanguage;
use App\Messaging\Templates\Templates;
use App\Planning\Alerts;
use App\Support\Values;

/**
 * Meta's answer on a template (approved, refused, paused…), sent to the webhook: a super admin reads it
 * under "To check", without going back to the list of messages.
 */
final class TemplateEvents
{
    private const TEXTS = [
        'APPROVED' => '“%message%”, %language% version: approved by Meta. WhatsApp now sends it in this language.',
        'REJECTED' => '“%message%”, %language% version: refused by Meta (reason: %reason%). Correct the text in its language tab and save it again.',
        'PAUSED' => '“%message%”, %language% version: paused by Meta (too many people blocked it or reported it). Meanwhile, WhatsApp sends the English version, or else the French one.',
        'DISABLED' => '“%message%”, %language% version: disabled by Meta. Rewrite the text in its language tab and save it again.',
    ];

    public function __construct(
        private readonly Templates $templates,
        private readonly Alerts $alerts,
    ) {
    }

    /** @param array<mixed> $value the "value" of a message_template_status_update change */
    public function record(array $value): void
    {
        $event = \is_string($value['event'] ?? null) ? $value['event'] : '';
        $language = array_search($value['message_template_language'] ?? null, MessageLanguage::META, true);
        $code = $this->code(Values::string($value, 'message_template_name'));
        if (!isset(self::TEXTS[$event]) || false === $language || null === $code) {
            return;
        }
        $reason = \is_string($value['reason'] ?? null) && 'NONE' !== $value['reason'] ? $value['reason'] : null;
        $this->alerts->add(null, self::TEXTS[$event], [
            '%message%' => Alerts::trans($this->templates->template($code)->title),
            '%language%' => Alerts::language($language),
            '%reason%' => $reason ?? Alerts::trans('not given'),
        ]);
    }

    /** The message sent through this template at Meta, or null for another template of the account. */
    private function code(string $name): ?string
    {
        foreach (Templates::CODES as $code) {
            if ('' !== $name && $this->templates->template($code)->whatsappName === $name) {
                return $code;
            }
        }

        return null;
    }
}
