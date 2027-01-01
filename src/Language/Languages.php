<?php

namespace App\Language;

use Symfony\Component\HttpFoundation\Request;

/**
 * Langues de l'interface. Le choix est gardé un an dans un cookie ; sans lui, la langue du navigateur si elle est
 * proposée, sinon le français. Les données de la base (noms, postes, textes des messages) ne sont pas traduites.
 */
final class Languages
{
    public const COOKIE = 'langue';
    public const DEFAULT = 'fr';

    /** Code => nom de la langue dans cette langue. */
    public const NAMES = [
        'fr' => 'Français',
        'en' => 'English',
        'de' => 'Deutsch',
        'es' => 'Español',
        'pt' => 'Português',
    ];

    public static function isOffered(?string $code): bool
    {
        return \is_string($code) && isset(self::NAMES[$code]);
    }

    /** Le choix gardé dans le cookie, s'il y en a un. */
    public static function chosen(Request $request): ?string
    {
        $picked = $request->cookies->get(self::COOKIE);

        return self::isOffered($picked) ? $picked : null;
    }

    /**
     * Le cookie d'abord ; puis la langue de l'adresse (/en/…, /de/…), qui est un choix ; les adresses en français, sans
     * préfixe, sont aussi celles d'avant les traductions : pour elles, la langue du navigateur.
     */
    public static function for(Request $request, ?string $fromUrl = null): string
    {
        if (null !== $picked = self::chosen($request)) {
            return $picked;
        }
        if (self::isOffered($fromUrl) && self::DEFAULT !== $fromUrl) {
            return $fromUrl;
        }

        // getPreferredLanguage rend la première proposée quand le navigateur n'en dit rien : le français.
        return $request->getPreferredLanguage(array_keys(self::NAMES)) ?? self::DEFAULT;
    }
}
