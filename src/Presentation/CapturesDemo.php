<?php

namespace App\Presentation;

/**
 * Les captures de la démo (public/images/demo/<langue>), prises sur un écran de 360 px avec des données inventées :
 * la hauteur de chaque page et le centre des éléments touchés, dans l'ordre. Elles changent d'une langue à l'autre.
 * Généré avec les captures : à refaire si les pages publiques changent.
 */
final class CapturesDemo
{
    public const PAR_LANGUE = [
        'fr' => ['reglages' => ['hauteur' => 1907, 'touches' => [[52, 699], [154, 966], [43, 1102], [120, 1548]]], 'reglages-ok' => ['hauteur' => 2051, 'touches' => []], 'dispos' => ['hauteur' => 2939, 'touches' => [[150, 1310], [245, 1746], [150, 2036], [79, 2580]]], 'dispos-ok' => ['hauteur' => 3062, 'touches' => []], 'services' => ['hauteur' => 2042, 'touches' => [[75, 952]]], 'services-ok' => ['hauteur' => 2132, 'touches' => []]],
        'en' => ['reglages' => ['hauteur' => 1876, 'touches' => [[52, 672], [154, 958], [43, 1093], [94, 1517]]], 'reglages-ok' => ['hauteur' => 2020, 'touches' => []], 'dispos' => ['hauteur' => 2916, 'touches' => [[150, 1310], [245, 1746], [150, 2036], [49, 2580]]], 'dispos-ok' => ['hauteur' => 3019, 'touches' => []], 'services' => ['hauteur' => 2018, 'touches' => [[52, 977]]], 'services-ok' => ['hauteur' => 2109, 'touches' => []]],
        'de' => ['reglages' => ['hauteur' => 2042, 'touches' => [[52, 795], [154, 1081], [43, 1226], [132, 1661]]], 'reglages-ok' => ['hauteur' => 2186, 'touches' => []], 'dispos' => ['hauteur' => 2961, 'touches' => [[150, 1310], [245, 1746], [150, 2036], [71, 2580]]], 'dispos-ok' => ['hauteur' => 3084, 'touches' => []], 'services' => ['hauteur' => 2218, 'touches' => [[81, 1027]]], 'services-ok' => ['hauteur' => 2309, 'touches' => []]],
        'es' => ['reglages' => ['hauteur' => 1866, 'touches' => [[52, 672], [154, 939], [43, 1068], [119, 1484]]], 'reglages-ok' => ['hauteur' => 2010, 'touches' => []], 'dispos' => ['hauteur' => 2934, 'touches' => [[150, 1283], [245, 1719], [150, 2009], [66, 2553]]], 'dispos-ok' => ['hauteur' => 3057, 'touches' => []], 'services' => ['hauteur' => 2064, 'touches' => [[62, 952]]], 'services-ok' => ['hauteur' => 2155, 'touches' => []]],
        'pt' => ['reglages' => ['hauteur' => 1976, 'touches' => [[52, 747], [154, 1014], [43, 1160], [145, 1594]]], 'reglages-ok' => ['hauteur' => 2120, 'touches' => []], 'dispos' => ['hauteur' => 2934, 'touches' => [[150, 1283], [245, 1719], [150, 2009], [66, 2553]]], 'dispos-ok' => ['hauteur' => 3057, 'touches' => []], 'services' => ['hauteur' => 2112, 'touches' => [[65, 1000]]], 'services-ok' => ['hauteur' => 2203, 'touches' => []]],
    ];

    /** @return array<string, array{hauteur: int, touches: list<array{int, int}>}> */
    public static function pour(string $langue): array
    {
        return self::PAR_LANGUE[$langue] ?? self::PAR_LANGUE['fr'];
    }
}
