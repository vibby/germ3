<?php

namespace App\Tests\Support;

use PHPUnit\Framework\Assert;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * What a test takes as given, checked: the test fails at once, with a clear message, when it is not so.
 * PHPStan then knows the type (an entity found, a field of the right kind).
 */
final class Given
{
    /**
     * @template T
     *
     * @param T|null $value
     *
     * @return T
     */
    public static function found(mixed $value, string $what = 'The test data'): mixed
    {
        Assert::assertNotNull($value, $what.' should exist.');

        return $value;
    }

    /** A select, radio buttons or a checkbox of the form. */
    public static function choice(Form $form, string $name): ChoiceFormField
    {
        $field = $form[$name];
        Assert::assertInstanceOf(ChoiceFormField::class, $field, $name.' should be a choice field.');

        return $field;
    }

    /** A single field of the form (not a group of fields with the same name). */
    public static function field(Form $form, string $name): FormField
    {
        $field = $form[$name];
        Assert::assertInstanceOf(FormField::class, $field, $name.' should be a single field.');

        return $field;
    }

    /** The e-mail that was sent (an e-mail with a subject and bodies, not a raw message). */
    public static function email(RawMessage|false|null $message): Email
    {
        Assert::assertInstanceOf(Email::class, $message, 'An e-mail should have been sent.');

        return $message;
    }

    /**
     * @param array<RawMessage> $messages
     *
     * @return list<Email>
     */
    public static function emails(array $messages): array
    {
        return array_map(self::email(...), array_values($messages));
    }

    /** A value read from decoded JSON or a grid that should be text. */
    public static function string(mixed $value): string
    {
        Assert::assertIsString($value);

        return $value;
    }

    /** A value read from decoded JSON or a grid that should be a number. */
    public static function int(mixed $value): int
    {
        Assert::assertIsInt($value);

        return $value;
    }

    /**
     * A value read from decoded JSON that should be an array (a list or an object).
     *
     * @return array<mixed>
     */
    public static function array(mixed $value): array
    {
        Assert::assertIsArray($value);

        return $value;
    }

    /**
     * The last element of a list that should not be empty.
     *
     * @template T
     *
     * @param array<T> $list
     *
     * @return T
     */
    public static function last(array $list): mixed
    {
        Assert::assertNotEmpty($list, 'The list should not be empty.');

        return $list[array_key_last($list)];
    }

    /**
     * The first element of a list that should not be empty.
     *
     * @template T
     *
     * @param array<T> $list
     *
     * @return T
     */
    public static function first(array $list): mixed
    {
        Assert::assertNotEmpty($list, 'The list should not be empty.');

        return $list[array_key_first($list)];
    }

    /** The part of the text that the pattern captures (the whole match for group 0). */
    public static function match(string $pattern, string $text, int $group = 0): string
    {
        Assert::assertSame(1, preg_match($pattern, $text, $found), $text);
        Assert::assertArrayHasKey($group, $found);

        return $found[$group];
    }
}
