<?php

namespace App\Messagerie\Canaux;

use App\Entity\Personne;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Tous les canaux de messages, dans l'ordre de Personne::CANAUX. */
final class Canaux
{
    /** @var array<string, CanalDeMessages> */
    private array $canaux = [];

    /** @param iterable<CanalDeMessages> $canaux */
    public function __construct(#[AutowireIterator(CanalDeMessages::ETIQUETTE)] iterable $canaux)
    {
        foreach ($canaux as $canal) {
            $this->canaux[$canal->code()] = $canal;
        }
        $ordre = array_flip(array_keys(Personne::CANAUX));
        uksort($this->canaux, static fn (string $a, string $b) => ($ordre[$a] ?? \PHP_INT_MAX) <=> ($ordre[$b] ?? \PHP_INT_MAX) ?: strcmp($a, $b));
    }

    /** @return array<string, CanalDeMessages> */
    public function tous(): array
    {
        return $this->canaux;
    }

    public function canal(string $code): ?CanalDeMessages
    {
        return $this->canaux[$code] ?? null;
    }
}
