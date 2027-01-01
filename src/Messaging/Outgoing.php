<?php

namespace App\Messaging;

use App\Language\InLanguage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A sentence sent to a person (a thank-you, a confirmation, an e-mail subject), in their language,
 * whatever the language of the page or the task that sends it.
 */
final class Outgoing
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /** @param array<string, string|int> $values */
    public function to(\App\Entity\Person $person, string $text, array $values = []): string
    {
        return $this->translator->trans($text, $values, null, InLanguage::of($person));
    }
}
