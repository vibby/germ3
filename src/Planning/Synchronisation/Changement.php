<?php

namespace App\Planning\Synchronisation;

use App\Entity\Duty;

/** Une place modifiée dans le Sheet par un responsable. */
final class Changement
{
    public function __construct(
        public readonly string $date,
        public readonly \App\Entity\Duty $poste,
        public readonly ?string $avant,
        public readonly ?string $apres,
    ) {
    }
}
