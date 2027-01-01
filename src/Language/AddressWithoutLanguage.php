<?php

namespace App\Language;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RouterInterface;

/**
 * Every page's address starts with its language (/fr/…, /en/…). An address without one is redirected to the page in
 * the visitor's language (their choice, otherwise their browser's, otherwise English):
 * - "/" goes to the home page;
 * - the French addresses of before, without /fr (links sent by WhatsApp, e-mail or Telegram, bookmarks, calendar
 *   subscriptions), go to the same page, permanently. A form sent to one keeps its method and body (308).
 *
 * The router found no page: this runs before the error pages and the API's errors.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 20)]
final class AddressWithoutLanguage
{
    public function __construct(private readonly RouterInterface $router)
    {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$event->getThrowable() instanceof NotFoundHttpException || !$event->getThrowable()->getPrevious() instanceof ResourceNotFoundException) {
            return;
        }
        $address = $this->address($request);
        if (null !== $address) {
            $query = $request->getQueryString();
            $event->setResponse(new RedirectResponse($address.(null === $query ? '' : '?'.$query), match (true) {
                '/' === $request->getPathInfo() => RedirectResponse::HTTP_FOUND,
                $request->isMethodSafe() => RedirectResponse::HTTP_MOVED_PERMANENTLY,
                default => RedirectResponse::HTTP_PERMANENTLY_REDIRECT,
            }));
        }
    }

    private function address(Request $request): ?string
    {
        $path = $request->getPathInfo();
        $language = Languages::for($request);
        if ('/' === $path) {
            return $this->router->generate('home', ['_locale' => $language]);
        }
        // An address that has a language, or is not a page (the API, the webhooks…): a true 404.
        if (1 === preg_match('#^/(fr|en|de|es|pt|api|webhook|_[a-z]+)(/|$)#', $path)) {
            return null;
        }
        try {
            $found = $this->router->match('/fr'.$path);
        } catch (RoutingException) {
            return null;
        }
        $route = $found['_route'] ?? null;
        if (!\is_string($route) || 'fr' !== ($found['_locale'] ?? null)) {
            return null;
        }
        $parameters = array_filter($found, static fn ($name) => !str_starts_with((string) $name, '_'), \ARRAY_FILTER_USE_KEY);
        // The route's name without its ".fr": the same page in the visitor's language.
        $name = preg_replace('/\.fr$/', '', $route) ?? $route;

        try {
            return $this->router->generate($name, ['_locale' => $language] + $parameters);
        } catch (RoutingException) {
            return null;
        }
    }
}
