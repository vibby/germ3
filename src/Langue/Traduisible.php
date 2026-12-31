<?php

namespace App\Langue;

use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Les textes à montrer, traduits au moment de l'affichage (|trans des messages flash, des erreurs de Champ…) :
 * the English text, with its %name% parameters, is the key.
 */
final class Traduisible
{
    /** @var array<string, string>|null key → French text, read from translations/messages.fr.yaml */
    private static ?array $francais = null;

    /**
     * Le texte d'une erreur, traduisible s'il a été prévu pour : une erreur venue d'ailleurs (Meta, Google…) reste
     * telle quelle, faute de clé au catalogue.
     */
    public static function de(\Throwable $erreur): TranslatableMessage
    {
        return method_exists($erreur, 'texte') ? $erreur->texte() : new TranslatableMessage($erreur->getMessage());
    }

    /** Le texte français d'un texte traduisible, pour un journal ou une erreur (getMessage). */
    public static function enFrancais(mixed $texte): string
    {
        if ($texte instanceof Phrases) {
            return $texte->enFrancais();
        }
        if ($texte instanceof TranslatableMessage) {
            return strtr(self::francais($texte->getMessage()), array_map(self::enFrancais(...), $texte->getParameters()));
        }

        if (\is_string($texte)) {
            return self::francais($texte);
        }

        return \is_scalar($texte) || $texte instanceof \Stringable ? (string) $texte : '';
    }

    /** The French text of a key, without the translator (logs, exceptions): the key itself if it has none. */
    public static function francais(string $cle): string
    {
        self::$francais ??= Yaml::parseFile(\dirname(__DIR__, 2).'/translations/messages.fr.yaml') ?? [];

        return self::$francais[$cle] ?? $cle;
    }
}
