<?php

namespace App\Planning\Sync;

use App\Entity\Duty;

/** A slot changed in the Sheet by a coordinator. */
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
