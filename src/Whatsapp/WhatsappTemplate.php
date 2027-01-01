<?php

namespace App\Whatsapp;

/** A message template as Meta knows it. */
final class WhatsappTemplate
{
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly string $category,
        public readonly string $text,
        public readonly ?string $reason = null,
        /** @var ?list<string> the buttons' texts; null: unknown */
        public readonly ?array $buttons = null,
    ) {
    }

    /** Meta accepts no change during a review. */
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
