<?php

namespace App\Twig;

use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/** {{ alert|alert_text }}: an alert in the page's language. */
final class AlertExtension extends AbstractExtension
{
    public function __construct(private readonly \App\Planning\Alerts $alerts, private readonly RequestStack $requests)
    {
    }

    public function getFilters(): array
    {
        return [new TwigFilter('alert_text', fn (\App\Entity\Alert $alert): string => $this->alerts->of($alert, $this->requests->getCurrentRequest()?->getLocale() ?? 'fr'))];
    }
}
