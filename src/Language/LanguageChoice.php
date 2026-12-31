<?php

namespace App\Language;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Choisit la langue de la page, après le routeur (32) et avant le LocaleListener de Symfony (16), qui la reprend de
 * l'attribut _locale pour la requête, le traducteur et les liens générés.
 *
 * Chaque page a une adresse par langue. Quand la personne a choisi sa langue (cookie), une page demandée dans une
 * autre langue est renvoyée vers son adresse dans la langue choisie : les anciens liens restent bons.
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
        $deLAdresse = $request->attributes->get('_locale');
        $langue = Languages::for($request, \is_string($deLAdresse) ? $deLAdresse : null);
        $route = $request->attributes->get('_route');

        if ($event->isMainRequest() && \is_string($route) && 'language' !== $route && \is_string($deLAdresse)
            && $deLAdresse !== $langue && $request->isMethod('GET') && null !== Languages::chosen($request)) {
            $adresse = $this->urls->generate($route, ['_locale' => $langue] + (array) $request->attributes->get('_route_params', []));
            $requete = $request->getQueryString();
            $event->setResponse(new RedirectResponse($adresse.(null === $requete ? '' : '?'.$requete)));

            return;
        }

        $request->setLocale($langue);
        $request->attributes->set('_locale', $langue);
    }
}
