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

    /** @var array<string, string>|null key → English text, read from translations/messages.en.yaml */
    private static ?array $english = null;

    /**
     * Le texte d'une erreur, traduisible s'il a été prévu pour : une erreur venue d'ailleurs (Meta, Google…) reste
     * telle quelle, faute de clé au catalogue.
     */
    public static function of(\Throwable $error): TranslatableMessage
    {
        return method_exists($error, 'translatableText') ? $error->translatableText() : new TranslatableMessage($error->getMessage());
    }

    /** Le texte français d'un texte traduisible, pour un journal ou une erreur (getMessage). */
    public static function inFrench(mixed $text): string
    {
        if ($text instanceof Phrases) {
            return $text->inFrench();
        }
        if ($text instanceof TranslatableMessage) {
            return strtr(self::french($text->getMessage()), array_map(self::inFrench(...), $text->getParameters()));
        }

        if (\is_string($text)) {
            return self::french($text);
        }

        return \is_scalar($text) || $text instanceof \Stringable ? (string) $text : '';
    }

    /** The English text of a translatable text, for the API: the key is the English text. */
    public static function inEnglish(mixed $text): string
    {
        if ($text instanceof Phrases) {
            return $text->inEnglish();
        }
        if ($text instanceof TranslatableMessage) {
            return strtr(self::english($text->getMessage()), array_map(self::inEnglish(...), $text->getParameters()));
        }
        if (\is_string($text)) {
            return self::english($text);
        }

        return \is_scalar($text) || $text instanceof \Stringable ? (string) $text : '';
    }

    /** The English text of a key: the key itself, unless the catalogue words it otherwise (formal variants…). */
    public static function english(string $key): string
    {
        self::$english ??= Yaml::parseFile(\dirname(__DIR__, 2).'/translations/messages.en.yaml') ?? [];

        return self::$english[$key] ?? $key;
    }

    /** The French text of a key, without the translator (logs, exceptions): the key itself if it has none. */
    public static function french(string $key): string
    {
        self::$french ??= Yaml::parseFile(\dirname(__DIR__, 2).'/translations/messages.fr.yaml') ?? [];

        return self::$french[$key] ?? $key;
    }
}
