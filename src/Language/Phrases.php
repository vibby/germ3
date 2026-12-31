<?php

namespace App\Language;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Des phrases mises bout à bout, chacune traduite : « Texte enregistré. » suivi de ce qu'a fait chaque canal. Un
 * texte simple est sa propre clé.
 */
final class Phrases implements TranslatableInterface
{
    /** @var list<string|TranslatableInterface> */
    private array $phrases;

    public function __construct(string|TranslatableInterface|null ...$phrases)
    {
        $this->phrases = array_values(array_filter($phrases, static fn ($p): bool => null !== $p && '' !== $p));
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return implode(' ', array_map(static fn ($p): string => $p instanceof TranslatableInterface ? $p->trans($translator, $locale) : $translator->trans($p, [], null, $locale), $this->phrases));
    }

    public function inEnglish(): string
    {
        return implode(' ', array_map(Translatable::inEnglish(...), $this->phrases));
    }

    public function inFrench(): string
    {
        return implode(' ', array_map(Translatable::inFrench(...), $this->phrases));
    }
}
