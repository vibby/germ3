<?php

namespace App\Language;

use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Une erreur à montrer dont le texte a des valeurs : le texte français, avec ses %nom%, sert de clé de traduction.
 * getMessage() gives the filled-in French text, pour les journaux et les tests.
 *   throw Refus::translatable('Cette adresse est déjà celle de %nom%.', ['%nom%' => $nom]);
 * Une erreur au texte fixe n'en a pas besoin : son texte est sa clé (voir Traduisible::de).
 */
trait HasMessage
{
    private ?TranslatableMessage $text = null;

    /** @param array<string, mixed> $valeurs des textes, des nombres ou des TranslatableInterface */
    public static function translatable(string $texte, array $valeurs = [], ?\Throwable $precedente = null): static
    {
        $francais = array_map(static fn ($v): string => $v instanceof TranslatableInterface ? Translatable::inFrench($v) : (string) $v, $valeurs);
        $erreur = new static(strtr(Translatable::french($texte), $francais), 0, $precedente);
        $erreur->text = new TranslatableMessage($texte, $valeurs);

        return $erreur;
    }

    public function text(): TranslatableMessage
    {
        return $this->text ?? new TranslatableMessage($this->getMessage());
    }
}
