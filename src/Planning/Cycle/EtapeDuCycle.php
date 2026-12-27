<?php

namespace App\Planning\Cycle;

use App\Planning\Trimestre\PeriodeTrimestre;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** Une étape programmée du cycle d'un trimestre (voir CycleTrimestre::ETAPES). */
#[AutoconfigureTag]
interface EtapeDuCycle
{
    /** Clé de CycleTrimestre::ETAPES. */
    public function code(): string;

    /** @return string résumé de ce qui a été fait */
    public function executer(PeriodeTrimestre $periode): string;
}
