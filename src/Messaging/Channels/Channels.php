<?php

namespace App\Messaging\Channels;

use App\Entity\Person;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Tous les canaux de messages, dans l'ordre de Personne::CANAUX. */
final class Channels
{
    /** @var array<string, MessageChannel> */
    private array $channels = [];

    /** @param iterable<MessageChannel> $channels */
    public function __construct(#[AutowireIterator(MessageChannel::TAG)] iterable $channels)
    {
        foreach ($channels as $canal) {
            $this->channels[$canal->code()] = $canal;
        }
        $ordre = array_flip(array_keys(\App\Entity\Person::CHANNELS));
        uksort($this->channels, static fn (string $a, string $b) => ($ordre[$a] ?? \PHP_INT_MAX) <=> ($ordre[$b] ?? \PHP_INT_MAX) ?: strcmp($a, $b));
    }

    /** @return array<string, MessageChannel> */
    public function all(): array
    {
        return $this->channels;
    }

    public function channel(string $code): ?MessageChannel
    {
        return $this->channels[$code] ?? null;
    }
}
