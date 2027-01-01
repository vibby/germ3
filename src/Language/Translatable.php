<?php

namespace App\Language;

use App\Support\Values;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Yaml\Yaml;

/**
 * Texts to show, translated when displayed (|trans of flash messages, of Field errors…):
 * the English text, with its %name% parameters, is the key.
 */
final class Translatable
{
    /** @var array<string, string>|null key → French text, read from translations/messages.fr.yaml */
    private static ?array $french = null;

    /** @var array<string, string>|null key → English text, read from translations/messages.en.yaml */
    private static ?array $english = null;

    /**
     * An error's text, translatable if it was meant to be: an error from elsewhere (Meta, Google…) stays as it is,
     * for lack of a key in the catalogue.
     */
    public static function of(\Throwable $error): TranslatableMessage
    {
        // Errors made with HasMessage keep their English key and values.
        return method_exists($error, 'text') && ($text = $error->text()) instanceof TranslatableMessage ? $text : new TranslatableMessage($error->getMessage());
    }

    /** The French text of a translatable text, for a log or an error (getMessage). */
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
        self::$english ??= self::catalogue('en');

        return self::$english[$key] ?? $key;
    }

    /** The French text of a key, without the translator (logs, exceptions): the key itself if it has none. */
    public static function french(string $key): string
    {
        self::$french ??= self::catalogue('fr');

        return self::$french[$key] ?? $key;
    }

    /** @return array<string, string> key => text */
    private static function catalogue(string $language): array
    {
        $texts = [];
        foreach (Values::map(Yaml::parseFile(\dirname(__DIR__, 2).'/translations/messages.'.$language.'.yaml')) as $key => $text) {
            $texts[$key] = Values::string([$text], 0);
        }

        return $texts;
    }
}
