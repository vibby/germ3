<?php

namespace App\Language;

use App\Entity\Person;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Prépare un e-mail dans la langue de son destinataire, quelle que soit celle de la page qui l'envoie
 * (un responsable en anglais invite une personne qui lit le français).
 */
final class InLanguage
{
    public function __construct(private readonly LocaleSwitcher $locales)
    {
    }

    public static function of(?\App\Entity\Person $personne): string
    {
        return $personne?->getLanguage() ?? Languages::DEFAULT;
    }

    /**
     * @template T
     *
     * @param callable(): T $faire
     *
     * @return T
     */
    public function run(string $langue, callable $faire): mixed
    {
        return $this->locales->runWithLocale(Languages::isOffered($langue) ? $langue : Languages::DEFAULT, $faire);
    }
}
