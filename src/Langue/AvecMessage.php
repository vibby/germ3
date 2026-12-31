<?php

namespace App\Langue;

use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Une erreur à montrer dont le texte a des valeurs : le texte français, avec ses %nom%, sert de clé de traduction.
 * getMessage() gives the filled-in French text, pour les journaux et les tests.
 *   throw Refus::traduisible('Cette adresse est déjà celle de %nom%.', ['%nom%' => $nom]);
 * Une erreur au texte fixe n'en a pas besoin : son texte est sa clé (voir Traduisible::de).
 */
trait AvecMessage
{
    private ?TranslatableMessage $texte = null;

    /** @param array<string, mixed> $valeurs des textes, des nombres ou des TranslatableInterface */
    public static function traduisible(string $texte, array $valeurs = [], ?\Throwable $precedente = null): static
    {
        $francais = array_map(static fn ($v): string => $v instanceof TranslatableInterface ? Traduisible::enFrancais($v) : (string) $v, $valeurs);
        $erreur = new static(strtr(Traduisible::francais($texte), $francais), 0, $precedente);
        $erreur->texte = new TranslatableMessage($texte, $valeurs);

        return $erreur;
    }

    public function texte(): TranslatableMessage
    {
        return $this->texte ?? new TranslatableMessage($this->getMessage());
    }
}
