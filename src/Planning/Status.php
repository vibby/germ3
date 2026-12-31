<?php

namespace App\Planning;

enum Status: string
{
    /** Placée dans le planning, pas encore de réponse. */
    case Planned = 'planifie';
    case Confirmed = 'confirme';
    case Refused = 'refuse';

    public function label(): string
    {
        return match ($this) {
            self::Planned => 'No reply',
            self::Confirmed => 'Confirmed',
            self::Refused => 'Désisté',
        };
    }
}
