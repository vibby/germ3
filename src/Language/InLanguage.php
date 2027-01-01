<?php

namespace App\Language;

use App\Entity\Person;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Prepares an e-mail in its recipient's language, whatever the language of the page that sends it
 * (a coordinator using English invites a person who reads French).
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
