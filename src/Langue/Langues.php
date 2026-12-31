<?php

namespace App\Langue;

use Symfony\Component\HttpFoundation\Request;

/**
 * Langues de l'interface. Le choix est gardé un an dans un cookie ; sans lui, la langue du navigateur si elle est
 * proposée, sinon le français. Les données de la base (noms, postes, textes des messages) ne sont pas traduites.
 */
final class Langues
{
    public const COOKIE = 'langue';
    public const PAR_DEFAUT = 'fr';

    /** Code => nom de la langue dans cette langue. */
    public const NOMS = [
        'fr' => 'Français',
        'en' => 'English',
        'de' => 'Deutsch',
        'es' => 'Español',
        'pt' => 'Português',
    ];

    public static function estProposee(?string $code): bool
    {
        return \is_string($code) && isset(self::NOMS[$code]);
    }

    public static function pour(Request $request): string
    {
        $choisie = $request->cookies->get(self::COOKIE);
        if (self::estProposee($choisie)) {
            return $choisie;
        }

        // getPreferredLanguage rend la première proposée quand le navigateur n'en dit rien : le français.
        return $request->getPreferredLanguage(array_keys(self::NOMS)) ?? self::PAR_DEFAUT;
    }
}
