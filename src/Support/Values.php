<?php

namespace App\Support;

/**
 * Typed reading of decoded data (JSON from Meta, Google, IGN, Telegram…): each method follows a
 * path of keys and gives a value of the expected type, or a default when the path is missing or
 * the value is of another type. The data of other services is never trusted as such.
 */
final class Values
{
    /** The value at the end of the path, or null. */
    public static function at(mixed $data, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if (!\is_array($data) || !\array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }

    /** A string, a number read as a string, or $default. */
    public static function string(mixed $data, string|int ...$path): string
    {
        return self::nullableString($data, ...$path) ?? '';
    }

    public static function nullableString(mixed $data, string|int ...$path): ?string
    {
        $value = self::at($data, ...$path);

        return match (true) {
            \is_string($value) => $value,
            \is_int($value), \is_float($value) => (string) $value,
            default => null,
        };
    }

    public static function int(mixed $data, string|int ...$path): int
    {
        return self::nullableInt($data, ...$path) ?? 0;
    }

    /** A whole number, also written as a string ("12"), or null. */
    public static function nullableInt(mixed $data, string|int ...$path): ?int
    {
        $value = self::at($data, ...$path);

        return match (true) {
            \is_int($value) => $value,
            \is_string($value) && 1 === preg_match('/^-?\d+$/', $value) => (int) $value,
            \is_float($value) && floor($value) === $value => (int) $value,
            default => null,
        };
    }

    public static function float(mixed $data, string|int ...$path): ?float
    {
        $value = self::at($data, ...$path);

        return \is_int($value) || \is_float($value) ? (float) $value : (\is_string($value) && is_numeric($value) ? (float) $value : null);
    }

    public static function bool(mixed $data, string|int ...$path): bool
    {
        return true === self::at($data, ...$path);
    }

    /** @return list<mixed> the values of an array (its keys dropped), or an empty list */
    public static function list(mixed $data, string|int ...$path): array
    {
        $value = self::at($data, ...$path);

        return \is_array($value) ? array_values($value) : [];
    }

    /** @return array<string, mixed> an array with its string keys only, or an empty array */
    public static function map(mixed $data, string|int ...$path): array
    {
        $value = self::at($data, ...$path);
        if (!\is_array($value)) {
            return [];
        }

        return array_filter($value, static fn ($key) => \is_string($key), \ARRAY_FILTER_USE_KEY);
    }

    /** @return list<string> the strings of a list (numbers read as strings), others skipped */
    public static function strings(mixed $data, string|int ...$path): array
    {
        $strings = [];
        foreach (self::list($data, ...$path) as $value) {
            if (null !== $string = self::nullableString($value)) {
                $strings[] = $string;
            }
        }

        return $strings;
    }

    /** Decoded JSON, or null if it is not valid JSON. */
    public static function decode(string $json): mixed
    {
        try {
            return json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }
}
