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

    public static function of(?\App\Entity\Person $person): string
    {
        return $person?->getLanguage() ?? Languages::DEFAULT;
    }

    /**
     * @template T
     *
     * @param callable(): T $todo
     *
     * @return T
     */
    public function run(string $language, callable $todo): mixed
    {
        return $this->locales->runWithLocale(Languages::isOffered($language) ? $language : Languages::DEFAULT, $todo);
    }
}
