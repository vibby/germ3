<?php

namespace App\Language;

use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Les textes à montrer, traduits au moment de l'affichage (|trans des messages flash, des erreurs de Champ…) :
 * the English text, with its %name% parameters, is the key.
 */
final class Translatable
{
    /** @var array<string, string>|null key → French text, read from translations/messages.fr.yaml */
    private static ?array $french = null;

    /**
     * Le texte d'une erreur, traduisible s'il a été prévu pour : une erreur venue d'ailleurs (Meta, Google…) reste
     * telle quelle, faute de clé au catalogue.
     */
    public static function of(\Throwable $erreur): TranslatableMessage
    {
        return method_exists($erreur, 'texte') ? $erreur->texte() : new TranslatableMessage($erreur->getMessage());
    }

    /** Le texte français d'un texte traduisible, pour un journal ou une erreur (getMessage). */
    public static function inFrench(mixed $texte): string
    {
        if ($texte instanceof Phrases) {
            return $texte->inFrench();
        }
        if ($texte instanceof TranslatableMessage) {
            return strtr(self::french($texte->getMessage()), array_map(self::inFrench(...), $texte->getParameters()));
        }

        if (\is_string($texte)) {
            return self::french($texte);
        }

        return \is_scalar($texte) || $texte instanceof \Stringable ? (string) $texte : '';
    }

    /** The French text of a key, without the translator (logs, exceptions): the key itself if it has none. */
    public static function french(string $cle): string
    {
        self::$french ??= Yaml::parseFile(\dirname(__DIR__, 2).'/translations/messages.fr.yaml') ?? [];

        return self::$french[$cle] ?? $cle;
    }
}
