<?php

namespace App\Planning\Cycle;

use App\Planning\Alerts;

/**
 * What a step of the cycle did: sentences kept as English keys and values (see Alerts), shown in the
 * reader's language.
 */
final class Summary
{
    /** @param list<array{trans: string, values: array<string, mixed>}> $sentences */
    public function __construct(public readonly array $sentences = [])
    {
    }

    /** @param array<string, mixed> $values */
    public function with(string $key, array $values = []): self
    {
        return new self([...$this->sentences, Alerts::trans($key, $values)]);
    }

    /**
     * "2 by WhatsApp, 1 by e-mail".
     *
     * @param array<string, int> $byChannel
     *
     * @return array{list: list<mixed>, separator: ?string}
     */
    public static function byChannel(array $byChannel): array
    {
        $parts = [];
        foreach (\App\Entity\Person::CHANNELS as $channel => $label) {
            if (($byChannel[$channel] ?? 0) > 0) {
                $parts[] = Alerts::trans(\App\Entity\Person::CHANNEL_EMAIL === $channel ? '%count% by e-mail' : '%count% by %channel%', ['%count%' => (string) $byChannel[$channel], '%channel%' => $label]);
            }
        }

        return Alerts::list($parts, ',');
    }
}
