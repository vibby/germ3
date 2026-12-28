<?php

namespace App\Whatsapp;

/** Un modèle de message tel que Meta le connaît. */
final class ModeleMessage
{
    public function __construct(
        public readonly string $id,
        public readonly string $statut,
        public readonly string $categorie,
        public readonly string $texte,
        public readonly ?string $motif = null,
        /** @var ?list<string> les textes des boutons ; null : inconnus */
        public readonly ?array $boutons = null,
    ) {
    }

    /** Meta n'accepte pas de modification pendant une vérification. */
    public function estModifiable(): bool
    {
        return \in_array($this->statut, ['APPROVED', 'REJECTED', 'PAUSED'], true);
    }

    public function statutLisible(): string
    {
        return match ($this->statut) {
            'APPROVED' => 'approuvé',
            'PENDING' => 'en cours de vérification',
            'REJECTED' => 'refusé',
            'PAUSED' => 'en pause',
            'DISABLED' => 'désactivé',
            default => mb_strtolower($this->statut),
        };
    }
}
