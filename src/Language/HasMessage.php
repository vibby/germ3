<?php

namespace App\Language;

use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Une erreur à montrer dont le texte a des valeurs : le texte français, avec ses %name%, sert de clé de traduction.
 * getMessage() gives the filled-in French text, pour les journaux et les tests.
 *   throw Refus::translatable('Cette adresse est déjà celle de %name%.', ['%name%' => $name]);
 * Une erreur au texte fixe n'en a pas besoin : son texte est sa clé (voir Traduisible::de).
 */
trait HasMessage
{
    private ?TranslatableMessage $text = null;

    /** @param array<string, mixed> $values des textes, des nombres ou des TranslatableInterface */
    public static function translatable(string $text, array $values = [], ?\Throwable $prior = null): static
    {
        $french = array_map(static fn ($v): string => $v instanceof TranslatableInterface ? Translatable::inFrench($v) : (string) $v, $values);
        $error = new static(strtr(Translatable::french($text), $french), 0, $prior);
        $error->text = new TranslatableMessage($text, $values);

        return $error;
    }

    public function text(): TranslatableMessage
    {
        return $this->text ?? new TranslatableMessage($this->getMessage());
    }
}
