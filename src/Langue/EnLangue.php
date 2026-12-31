<?php

namespace App\Langue;

use App\Entity\Person;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Prépare un e-mail dans la langue de son destinataire, quelle que soit celle de la page qui l'envoie
 * (un responsable en anglais invite une personne qui lit le français).
 */
final class EnLangue
{
    public function __construct(private readonly LocaleSwitcher $locales)
    {
    }

    public static function de(?\App\Entity\Person $personne): string
    {
        return $personne?->getLanguage() ?? Langues::PAR_DEFAUT;
    }

    /**
     * @template T
     *
     * @param callable(): T $faire
     *
     * @return T
     */
    public function faire(string $langue, callable $faire): mixed
    {
        return $this->locales->runWithLocale(Langues::estProposee($langue) ? $langue : Langues::PAR_DEFAUT, $faire);
    }
}
