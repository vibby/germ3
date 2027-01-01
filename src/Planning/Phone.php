<?php

namespace App\Planning;

/** Phone numbers, kept in the international format ("+33639980001") WhatsApp uses. */
final class Phone
{
    /** Without a country code, a number is French. Null if it is not a valid number. */
    public static function normalize(string $input): ?string
    {
        $number = (string) preg_replace('/\(0\)|[\s.\-\/()\x{00A0}\x{202F}]/u', '', trim($input));
        $number = (string) preg_replace('/^00/', '+', $number);
        $number = (string) preg_replace('/^0(?=[1-9]\d{8}$)/', '+33', $number);
        // "+33 06…": the zero is one too many.
        $number = (string) preg_replace('/^\+330(?=[1-9]\d{8}$)/', '+33', $number);
        if (str_starts_with($number, '+33') && !preg_match('/^\+33[1-9]\d{8}$/', $number)) {
            return null;
        }

        return preg_match('/^\+[1-9]\d{7,14}$/', $number) ? $number : null;
    }

    /** "06 39 98 00 01" for France, the international format otherwise. */
    public static function readable(string $number): string
    {
        return preg_match('/^\+33(\d)(\d{2})(\d{2})(\d{2})(\d{2})$/', $number, $m)
            ? '0'.implode(' ', \array_slice($m, 1))
            : $number;
    }
}
