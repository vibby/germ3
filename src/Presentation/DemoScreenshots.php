<?php

namespace App\Presentation;

/**
 * Les captures de la démo (public/images/demo/<langue>), prises sur un écran de 360 px avec des données inventées :
 * la hauteur de chaque page et le centre des éléments touchés, dans l'ordre. Elles changent d'une langue à l'autre.
 * Généré avec les captures : à refaire si les pages publiques changent.
 */
final class DemoScreenshots
{
    public const BY_LANGUAGE = [
        'fr' => ['reglages' => ['height' => 1926, 'taps' => [[53, 693], [154, 985], [43, 1121], [120, 1567]]], 'reglages-ok' => ['height' => 2070, 'taps' => []], 'dispos' => ['height' => 2932, 'taps' => [[150, 1303], [245, 1738], [150, 2029], [79, 2573]]], 'dispos-ok' => ['height' => 3055, 'taps' => []], 'services' => ['height' => 2035, 'taps' => [[75, 944]]], 'services-ok' => ['height' => 2125, 'taps' => []]],
        'en' => ['reglages' => ['height' => 1876, 'taps' => [[53, 666], [154, 958], [43, 1094], [94, 1517]]], 'reglages-ok' => ['height' => 2020, 'taps' => []], 'dispos' => ['height' => 2909, 'taps' => [[150, 1303], [245, 1738], [150, 2029], [49, 2573]]], 'dispos-ok' => ['height' => 3012, 'taps' => []], 'services' => ['height' => 2011, 'taps' => [[52, 970]]], 'services-ok' => ['height' => 2101, 'taps' => []]],
        'de' => ['reglages' => ['height' => 2061, 'taps' => [[52, 798], [154, 1099], [43, 1245], [132, 1679]]], 'reglages-ok' => ['height' => 2205, 'taps' => []], 'dispos' => ['height' => 2954, 'taps' => [[150, 1303], [245, 1738], [150, 2029], [71, 2573]]], 'dispos-ok' => ['height' => 3077, 'taps' => []], 'services' => ['height' => 2211, 'taps' => [[81, 1019]]], 'services-ok' => ['height' => 2302, 'taps' => []]],
        'es' => ['reglages' => ['height' => 1884, 'taps' => [[53, 666], [154, 958], [43, 1087], [119, 1503]]], 'reglages-ok' => ['height' => 2028, 'taps' => []], 'dispos' => ['height' => 2927, 'taps' => [[150, 1276], [245, 1711], [150, 2002], [66, 2546]]], 'dispos-ok' => ['height' => 3050, 'taps' => []], 'services' => ['height' => 2057, 'taps' => [[62, 944]]], 'services-ok' => ['height' => 2147, 'taps' => []]],
        'pt' => ['reglages' => ['height' => 1976, 'taps' => [[53, 741], [154, 1015], [43, 1161], [145, 1595]]], 'reglages-ok' => ['height' => 2120, 'taps' => []], 'dispos' => ['height' => 2927, 'taps' => [[150, 1276], [245, 1711], [150, 2002], [66, 2546]]], 'dispos-ok' => ['height' => 3050, 'taps' => []], 'services' => ['height' => 2105, 'taps' => [[65, 992]]], 'services-ok' => ['height' => 2195, 'taps' => []]],
    ];

    /** @return array<string, array{height: int, taps: list<array{int, int}>}> */
    public static function for(string $language): array
    {
        return self::BY_LANGUAGE[$language] ?? self::BY_LANGUAGE['fr'];
    }
}
