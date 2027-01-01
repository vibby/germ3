<?php

namespace App\Controller\Public;

use App\Language\Languages;
use App\Support\Values;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Changes the interface language and goes back to the page the visitor came from (on this site only), at its address
 * in the new language.
 * A mere preference: a link is enough, without a token.
 */
final class LanguageController extends AbstractController
{
    #[Route(['fr' => '/fr/langue/{code}', 'en' => '/en/language/{code}', 'de' => '/de/sprache/{code}', 'es' => '/es/idioma/{code}', 'pt' => '/pt/idioma/{code}'], name: 'language', requirements: ['code' => 'fr|en|de|es|pt'], methods: ['GET'])]
    public function choose(string $code, Request $request, RouterInterface $router): RedirectResponse
    {
        $back = $this->generateUrl('home', ['_locale' => $code]);
        $origin = $request->headers->get('referer');
        if (\is_string($origin)) {
            $parts = parse_url($origin);
            if (\is_array($parts) && ($parts['host'] ?? null) === $request->getHost() && isset($parts['path']) && str_starts_with($parts['path'], '/') && !str_starts_with($parts['path'], '//')) {
                $back = self::inLanguage($router, $parts['path'], $code).(isset($parts['query']) ? '?'.$parts['query'] : '');
            }
        }

        $response = new RedirectResponse($back);
        $response->headers->setCookie(Cookie::create(Languages::COOKIE, Languages::isOffered($code) ? $code : Languages::DEFAULT)
            ->withExpires(new \DateTimeImmutable('+1 year'))
            ->withSecure($request->isSecure())
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX));

        return $response;
    }

    /** The same path in another language, if it is a page that has one per language. */
    private static function inLanguage(RouterInterface $router, string $path, string $language): string
    {
        try {
            $found = $router->match($path);
        } catch (ExceptionInterface) {
            return $path;
        }
        if (!isset($found['_locale'], $found['_route'])) {
            return $path;
        }
        $parameters = array_filter($found, fn ($value, $name) => !str_starts_with((string) $name, '_'), \ARRAY_FILTER_USE_BOTH);

        try {
            return $router->generate(Values::string($found, '_route'), ['_locale' => $language] + $parameters);
        } catch (ExceptionInterface) {
            return $path;
        }
    }
}
