<?php

namespace App\Planning;

enum Statut: string
{
    /** Placée dans le planning, pas encore de réponse. */
    case Planifie = 'planifie';
    case Confirme = 'confirme';
    case Refuse = 'refuse';

    public function libelle(): string
    {
        return match ($this) {
            self::Planifie => 'Sans réponse',
            self::Confirme => 'Confirmé',
            self::Refuse => 'Désisté',
        };
    }
}
