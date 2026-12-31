<?php

namespace App\Whatsapp;

/** Un modèle de message tel que Meta le connaît. */
final class WhatsappTemplate
{
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly string $category,
        public readonly string $text,
        public readonly ?string $reason = null,
        /** @var ?list<string> les textes des boutons ; null : inconnus */
        public readonly ?array $buttons = null,
    ) {
    }

    /** Meta n'accepte pas de modification pendant une vérification. */
    public function isEditable(): bool
    {
        return \in_array($this->status, ['APPROVED', 'REJECTED', 'PAUSED'], true);
    }

    public function readableStatus(): string
    {
        return match ($this->status) {
            'APPROVED' => 'approved',
            'PENDING' => 'under review',
            'REJECTED' => 'refused',
            'PAUSED' => 'paused',
            'DISABLED' => 'disabled',
            default => mb_strtolower($this->status),
        };
    }
}
