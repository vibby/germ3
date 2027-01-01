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
        'fr' => ['reglages' => ['hauteur' => 1926, 'touches' => [[53, 693], [154, 985], [43, 1121], [120, 1567]]], 'reglages-ok' => ['hauteur' => 2070, 'touches' => []], 'dispos' => ['hauteur' => 2932, 'touches' => [[150, 1303], [245, 1738], [150, 2029], [79, 2573]]], 'dispos-ok' => ['hauteur' => 3055, 'touches' => []], 'services' => ['hauteur' => 2035, 'touches' => [[75, 944]]], 'services-ok' => ['hauteur' => 2125, 'touches' => []]],
        'en' => ['reglages' => ['hauteur' => 1876, 'touches' => [[53, 666], [154, 958], [43, 1094], [94, 1517]]], 'reglages-ok' => ['hauteur' => 2020, 'touches' => []], 'dispos' => ['hauteur' => 2909, 'touches' => [[150, 1303], [245, 1738], [150, 2029], [49, 2573]]], 'dispos-ok' => ['hauteur' => 3012, 'touches' => []], 'services' => ['hauteur' => 2011, 'touches' => [[52, 970]]], 'services-ok' => ['hauteur' => 2101, 'touches' => []]],
        'de' => ['reglages' => ['hauteur' => 2061, 'touches' => [[52, 798], [154, 1099], [43, 1245], [132, 1679]]], 'reglages-ok' => ['hauteur' => 2205, 'touches' => []], 'dispos' => ['hauteur' => 2954, 'touches' => [[150, 1303], [245, 1738], [150, 2029], [71, 2573]]], 'dispos-ok' => ['hauteur' => 3077, 'touches' => []], 'services' => ['hauteur' => 2211, 'touches' => [[81, 1019]]], 'services-ok' => ['hauteur' => 2302, 'touches' => []]],
        'es' => ['reglages' => ['hauteur' => 1884, 'touches' => [[53, 666], [154, 958], [43, 1087], [119, 1503]]], 'reglages-ok' => ['hauteur' => 2028, 'touches' => []], 'dispos' => ['hauteur' => 2927, 'touches' => [[150, 1276], [245, 1711], [150, 2002], [66, 2546]]], 'dispos-ok' => ['hauteur' => 3050, 'touches' => []], 'services' => ['hauteur' => 2057, 'touches' => [[62, 944]]], 'services-ok' => ['hauteur' => 2147, 'touches' => []]],
        'pt' => ['reglages' => ['hauteur' => 1976, 'touches' => [[53, 741], [154, 1015], [43, 1161], [145, 1595]]], 'reglages-ok' => ['hauteur' => 2120, 'touches' => []], 'dispos' => ['hauteur' => 2927, 'touches' => [[150, 1276], [245, 1711], [150, 2002], [66, 2546]]], 'dispos-ok' => ['hauteur' => 3050, 'touches' => []], 'services' => ['hauteur' => 2105, 'touches' => [[65, 992]]], 'services-ok' => ['hauteur' => 2195, 'touches' => []]],
    ];

    /** @return array<string, array{hauteur: int, touches: list<array{int, int}>}> */
    public static function for(string $language): array
    {
        return self::BY_LANGUAGE[$language] ?? self::BY_LANGUAGE['fr'];
    }
}
