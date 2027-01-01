<?php

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** swap_text(assignment, language): "samedi 9 janv. (sonorisation)", for the exchanges of services. */
final class SwapExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('swap_text', \App\Planning\Swap\Swaps::service(...))];
    }
}
