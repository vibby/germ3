<?php

namespace App\Presentation;

/**
 * The demo screenshots (public/images/demo/<language>), taken on a 360 px screen with invented data:
 * the height of each page and the centre of the tapped elements, in order. They change from one language to another.
 * Generated with the screenshots: to redo if the public pages change.
 */
final class DemoScreenshots
{
    public const BY_LANGUAGE = [
        'fr' => ['settings' => ['height' => 1926, 'taps' => [[53, 693], [154, 985], [43, 1121], [120, 1567]]], 'settings-ok' => ['height' => 2070, 'taps' => []], 'availability' => ['height' => 2932, 'taps' => [[150, 1303], [245, 1738], [150, 2029], [79, 2573]]], 'availability-ok' => ['height' => 3055, 'taps' => []], 'services' => ['height' => 2035, 'taps' => [[75, 944]]], 'services-ok' => ['height' => 2125, 'taps' => []]],
        'en' => ['settings' => ['height' => 1876, 'taps' => [[53, 666], [154, 958], [43, 1094], [94, 1517]]], 'settings-ok' => ['height' => 2020, 'taps' => []], 'availability' => ['height' => 2909, 'taps' => [[150, 1303], [245, 1738], [150, 2029], [49, 2573]]], 'availability-ok' => ['height' => 3012, 'taps' => []], 'services' => ['height' => 2011, 'taps' => [[52, 970]]], 'services-ok' => ['height' => 2101, 'taps' => []]],
        'de' => ['settings' => ['height' => 2061, 'taps' => [[52, 798], [154, 1099], [43, 1245], [132, 1679]]], 'settings-ok' => ['height' => 2205, 'taps' => []], 'availability' => ['height' => 2954, 'taps' => [[150, 1303], [245, 1738], [150, 2029], [71, 2573]]], 'availability-ok' => ['height' => 3077, 'taps' => []], 'services' => ['height' => 2211, 'taps' => [[81, 1019]]], 'services-ok' => ['height' => 2302, 'taps' => []]],
        'es' => ['settings' => ['height' => 1884, 'taps' => [[53, 666], [154, 958], [43, 1087], [119, 1503]]], 'settings-ok' => ['height' => 2028, 'taps' => []], 'availability' => ['height' => 2927, 'taps' => [[150, 1276], [245, 1711], [150, 2002], [66, 2546]]], 'availability-ok' => ['height' => 3050, 'taps' => []], 'services' => ['height' => 2057, 'taps' => [[62, 944]]], 'services-ok' => ['height' => 2147, 'taps' => []]],
        'pt' => ['settings' => ['height' => 1976, 'taps' => [[53, 741], [154, 1015], [43, 1161], [145, 1595]]], 'settings-ok' => ['height' => 2120, 'taps' => []], 'availability' => ['height' => 2927, 'taps' => [[150, 1276], [245, 1711], [150, 2002], [66, 2546]]], 'availability-ok' => ['height' => 3050, 'taps' => []], 'services' => ['height' => 2105, 'taps' => [[65, 992]]], 'services-ok' => ['height' => 2195, 'taps' => []]],
    ];

    /** @return array<string, array{height: int, taps: list<array{int, int}>}> */
    public static function for(string $language): array
    {
        return self::BY_LANGUAGE[$language] ?? self::BY_LANGUAGE['fr'];
    }
}
