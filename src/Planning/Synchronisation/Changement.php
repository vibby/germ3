<?php

namespace App\Planning\Synchronisation;

use App\Planning\Role;

/** Une place modifiée dans le Sheet par un responsable. */
final class Changement
{
    public function __construct(
        public readonly string $date,
        public readonly Role $role,
        public readonly ?string $avant,
        public readonly ?string $apres,
    ) {
    }
}
