<?php

namespace App\Langue;

use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Les textes à montrer, traduits au moment de l'affichage (|trans des messages flash, des erreurs de Champ…) :
 * le texte français, avec ses %nom%, sert de clé.
 */
final class Traduisible
{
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
            return strtr($texte->getMessage(), array_map(self::enFrancais(...), $texte->getParameters()));
        }

        return \is_scalar($texte) || $texte instanceof \Stringable ? (string) $texte : '';
    }
}
