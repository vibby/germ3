<?php

namespace App\Language;

use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * An error to show whose text has values: the English text, with its %name% parameters, is the translation key.
 * getMessage() gives the filled-in French text, for logs and tests.
 *   throw Refusal::translatable('This address is already %name%’s.', ['%name%' => $name]);
 * An error with a fixed text does not need it: its text is its key (see Translatable::of).
 */
trait HasMessage
{
    private ?TranslatableMessage $text = null;

    /** @param array<string, mixed> $values texts, numbers or TranslatableInterface */
    public static function translatable(string $text, array $values = [], ?\Throwable $prior = null): static
    {
        $french = array_map(static fn ($v): string => $v instanceof TranslatableInterface ? Translatable::inFrench($v) : (\is_scalar($v) || $v instanceof \Stringable ? (string) $v : ''), $values);
        $error = new static(strtr(Translatable::french($text), $french), 0, $prior);
        $error->text = new TranslatableMessage($text, $values);

        return $error;
    }

    public function text(): TranslatableMessage
    {
        return $this->text ?? new TranslatableMessage($this->getMessage());
    }
}
