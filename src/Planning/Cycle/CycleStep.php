<?php

namespace App\Planning\Cycle;

use App\Planning\Quarter\QuarterPeriod;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** A programmed step of a quarter's cycle (see QuarterCycle::STEPS). */
#[AutoconfigureTag]
interface CycleStep
{
    /** Key of QuarterCycle::STEPS. */
    public function code(): string;

    /** @return Summary what was done */
    public function run(QuarterPeriod $period): Summary;
}
