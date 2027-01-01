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
     * The cookie first; then the address's language (/en/…, /de/…), which is a choice; French addresses, without a
     * prefix, are also those from before the translations: for them, the browser's language.
     */
    public static function for(Request $request, ?string $fromUrl = null): string
    {
        if (null !== $picked = self::chosen($request)) {
            return $picked;
        }
        if (self::isOffered($fromUrl) && self::DEFAULT !== $fromUrl) {
            return $fromUrl;
        }

        // getPreferredLanguage returns the first offered one when the browser says nothing: French.
        return $request->getPreferredLanguage(array_keys(self::NAMES)) ?? self::DEFAULT;
    }
}
