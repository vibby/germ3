<?php

namespace App\Language;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Pose la langue de chaque requête, avant le LocaleListener de Symfony (priorité 16).
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 20)]
final class LanguageChoice
{
    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $request->setLocale(Languages::for($request));
    }
}
