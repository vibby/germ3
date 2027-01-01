<?php

namespace App\Language;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Chooses the page's language, after the router (32) and before Symfony's LocaleListener (16), which takes it from
 * the _locale attribute for the request, the translator and the generated links.
 *
 * Each page has one address per language. When the person has chosen their language (cookie), a page requested in
 * another language is redirected to its address in the chosen language: old links keep working.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 20)]
final class LanguageChoice
{
    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $fromUrl = $request->attributes->get('_locale');
        $language = Languages::for($request, \is_string($fromUrl) ? $fromUrl : null);
        $route = $request->attributes->get('_route');

        if ($event->isMainRequest() && \is_string($route) && 'language' !== $route && \is_string($fromUrl)
            && $fromUrl !== $language && $request->isMethod('GET') && null !== Languages::chosen($request)) {
            $address = $this->urls->generate($route, ['_locale' => $language] + (array) $request->attributes->get('_route_params', []));
            $query = $request->getQueryString();
            $event->setResponse(new RedirectResponse($address.(null === $query ? '' : '?'.$query)));

            return;
        }

        $request->setLocale($language);
        $request->attributes->set('_locale', $language);
    }
}
