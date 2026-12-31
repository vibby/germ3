<?php

namespace App\Planning\Sync;

use App\Entity\Duty;

/** Une place modifiée dans le Sheet par un responsable. */
final class Change
{
    public function __construct(
        public readonly string $date,
        public readonly \App\Entity\Duty $duty,
        public readonly ?string $before,
        public readonly ?string $after,
    ) {
    }
}
