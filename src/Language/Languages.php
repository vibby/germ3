<?php

namespace App\Language;

use Symfony\Component\HttpFoundation\Request;

/**
 * Interface languages. The choice is kept for a year in a cookie; without it, the browser's language if it is
 * offered, otherwise French. Database data (names, positions, message texts) is not translated.
 */
final class Languages
{
    public const COOKIE = 'langue';
    public const DEFAULT = 'fr';
    /** For a visitor whose browser asks for none of the five languages. */
    public const VISITOR_DEFAULT = 'en';

    /** Code => name of the language in that language. */
    public const NAMES = [
        'fr' => 'Français',
        'en' => 'English',
        'de' => 'Deutsch',
        'es' => 'Español',
        'pt' => 'Português',
    ];

    /** @phpstan-assert-if-true key-of<self::NAMES> $code */
    public static function isOffered(?string $code): bool
    {
        return \is_string($code) && isset(self::NAMES[$code]);
    }

    /** The choice kept in the cookie, if there is one. */
    public static function chosen(Request $request): ?string
    {
        $picked = $request->cookies->get(self::COOKIE);

        return self::isOffered($picked) ? $picked : null;
    }

    /**
     * The cookie first; then the address's language (/fr/…, /en/…), which is a choice; without either (an address
     * without a language), the browser's language if it is one of the five, otherwise English.
     */
    public static function for(Request $request, ?string $fromUrl = null): string
    {
        if (null !== $picked = self::chosen($request)) {
            return $picked;
        }
        if (self::isOffered($fromUrl)) {
            return $fromUrl;
        }

        return self::ofBrowser($request);
    }

    /** The browser's language if it is one of the five, otherwise English. */
    public static function ofBrowser(Request $request): string
    {
        // getPreferredLanguage gives the first one of the list when the browser asks for none of them.
        $language = $request->getPreferredLanguage([self::VISITOR_DEFAULT, ...array_keys(array_diff_key(self::NAMES, [self::VISITOR_DEFAULT => true]))]);

        return self::isOffered($language) ? $language : self::VISITOR_DEFAULT;
    }
}
