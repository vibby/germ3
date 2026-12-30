<?php

namespace App\Tests\Carte;

use App\Carte\CommunesIgn;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Réponses de l'IGN reprises de vraies réponses (décembre 2026), réduites. */
final class CommunesIgnTest extends TestCase
{
    /** @param array<string, list<array<string, string>>> $reponses requête (q, et citycode ou postcode) => propriétés des lieux */
    private static function ign(array $reponses, ?array &$demandes = []): CommunesIgn
    {
        return new CommunesIgn(new MockHttpClient(function (string $methode, string $url) use ($reponses, &$demandes) {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $q);
            $demandes[] = $q;
            $cle = $q['q'].(isset($q['citycode']) ? '@'.$q['citycode'] : '').(isset($q['postcode']) ? '#'.$q['postcode'] : '');

            return new MockResponse(json_encode(['features' => array_map(fn ($p) => ['properties' => $p], $reponses[$cle] ?? [])]));
        }));
    }

    public function testLesCodesPostauxDUneCommuneSeLisentSurSesVoies(): void
    {
        $nantes = ['name' => 'Nantes', 'postcode' => '44000', 'citycode' => '44109'];
        $ign = self::ign([
            'Nantes' => [$nantes, ['name' => 'Nantes-en-Ratier', 'postcode' => '38350', 'citycode' => '38273']],
            'rue@44109' => [['postcode' => '44100'], ['postcode' => '44000'], ['postcode' => '44300']],
            'avenue@44109' => [['postcode' => '44200']],
        ], $demandes);
        self::assertSame([['commune' => 'Nantes', 'codes_postaux' => ['44000', '44100', '44200', '44300']]], $ign->parNom('Nantes'));
        self::assertSame(['q' => 'Nantes', 'type' => 'municipality', 'limit' => '20', 'index' => 'address'], $demandes[0]);
    }

    public function testDesHomonymesRestentDistincts(): void
    {
        $ign = self::ign(['Saint-Denis' => [
            ['name' => 'Saint-Denis', 'postcode' => '97400', 'citycode' => '97411'],
            ['name' => 'Saint-Denis', 'postcode' => '93200', 'citycode' => '93066'],
            ['name' => 'Saint-Denis-en-Val', 'postcode' => '45560', 'citycode' => '45274'],
        ]]);
        self::assertCount(2, $ign->parNom('Saint-Denis'));
        self::assertSame([], self::ign([])->parNom('Nulle-part'));
    }

    public function testLesCommunesDUnCodePostal(): void
    {
        $ign = self::ign([
            '44470' => [['name' => 'Carquefou', 'postcode' => '44470'], ['name' => 'Mauves-sur-Loire', 'postcode' => '44470']],
            'rue#44470' => [['city' => 'Carquefou'], ['city' => 'Thouaré-sur-Loire']],
            '75011' => [['name' => 'Paris 11e Arrondissement', 'postcode' => '75011']],
            'rue#75011' => [['city' => 'Paris']],
        ]);
        self::assertSame(['Carquefou', 'Mauves-sur-Loire', 'Thouaré-sur-Loire'], $ign->parCodePostal('44470'));
        self::assertSame(['Paris'], $ign->parCodePostal('75011'));
        self::assertSame([], $ign->parCodePostal('SW1A 1AA'));
    }

    public function testLesOrthographesDUneCommuneSeValent(): void
    {
        self::assertSame(CommunesIgn::cle('Saint-Herblain'), CommunesIgn::cle('st herblain'));
        self::assertSame(CommunesIgn::cle('Thouaré-sur-Loire'), CommunesIgn::cle('THOUARE SUR LOIRE'));
    }

    public function testUnServiceEnPanne(): void
    {
        $this->expectException(\RuntimeException::class);
        (new CommunesIgn(new MockHttpClient(new MockResponse('', ['http_code' => 503]))))->parNom('Nantes');
    }
}
