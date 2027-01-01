<?php

namespace App\Messaging\Templates;

use Symfony\Contracts\Translation\TranslatableInterface;

/** Where a message stands on a channel: what the person really receives. */
final class ChannelStatus
{
    /**
     * @param string  $tone     ok, warning, error or neutral
     * @param ?string $action   label of the button that publishes the text on this channel ("Submit to Meta"), or null
     * @param ?string $outdated the text this channel still sends, if it is not germ's
     */
    public function __construct(
        public readonly string $tone,
        /** Translated when displayed. */
        public readonly string|TranslatableInterface $summary,
        public readonly string|TranslatableInterface|null $detail = null,
        public readonly ?string $action = null,
        public readonly ?string $outdated = null,
    ) {
    }
}
