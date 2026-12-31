<?php

namespace App\Controller;

use App\Language\Languages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Change la langue de l'interface et revient sur la page d'où vient le visiteur (de ce site seulement), à son adresse
 * dans la nouvelle langue.
 * Une simple préférence : un lien suffit, sans jeton.
 */
final class LanguageController extends AbstractController
{
    #[Route(['fr' => '/langue/{code}', 'en' => '/en/language/{code}', 'de' => '/de/sprache/{code}', 'es' => '/es/idioma/{code}', 'pt' => '/pt/idioma/{code}'], name: 'language', requirements: ['code' => 'fr|en|de|es|pt'], methods: ['GET'])]
    public function choose(string $code, Request $request, RouterInterface $routeur): RedirectResponse
    {
        $retour = $this->generateUrl('home', ['_locale' => $code]);
        $origine = $request->headers->get('referer');
        if (\is_string($origine)) {
            $morceaux = parse_url($origine);
            if (\is_array($morceaux) && ($morceaux['host'] ?? null) === $request->getHost() && str_starts_with($morceaux['path'] ?? '', '/') && !str_starts_with($morceaux['path'] ?? '', '//')) {
                $retour = self::inLanguage($routeur, $morceaux['path'], $code).(isset($morceaux['query']) ? '?'.$morceaux['query'] : '');
            }
        }

        $reponse = new RedirectResponse($retour);
        $reponse->headers->setCookie(Cookie::create(Languages::COOKIE, Languages::isOffered($code) ? $code : Languages::DEFAULT)
            ->withExpires(new \DateTimeImmutable('+1 year'))
            ->withSecure($request->isSecure())
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX));

        return $reponse;
    }

    /** Le même chemin dans une autre langue, si c'est une page qui en a une par langue. */
    private static function inLanguage(RouterInterface $routeur, string $chemin, string $langue): string
    {
        try {
            $trouve = $routeur->match($chemin);
        } catch (ExceptionInterface) {
            return $chemin;
        }
        if (!isset($trouve['_locale'], $trouve['_route'])) {
            return $chemin;
        }
        $parametres = array_filter($trouve, fn ($valeur, $nom) => !str_starts_with((string) $nom, '_'), \ARRAY_FILTER_USE_BOTH);

        try {
            return $routeur->generate($trouve['_route'], ['_locale' => $langue] + $parametres);
        } catch (ExceptionInterface) {
            return $chemin;
        }
    }
}
