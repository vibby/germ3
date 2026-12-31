<?php

namespace App\Google;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Client de l'API Google Sheets v4, avec le client HTTP de Symfony. */
final class GoogleSheetsClient implements SheetsClient
{
    private const API = 'https://sheets.googleapis.com/v4/spreadsheets/';

    /** Zone lue : largement assez pour 13 samedis et les lignes du culte. */
    private const RANGE = 'A1:AZ200';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly GoogleAuthorization $authorization,
    ) {
    }

    public function read(string $spreadsheetId): array
    {
        $donnees = $this->httpClient->request('GET', self::API.rawurlencode($spreadsheetId).'/values/'.self::RANGE, [
            'auth_bearer' => $this->authorization->accessToken(),
            'query' => [
                'valueRenderOption' => 'UNFORMATTED_VALUE',
                'dateTimeRenderOption' => 'SERIAL_NUMBER',
            ],
        ])->toArray();

        return $donnees['values'] ?? [];
    }

    public function writeMany(string $spreadsheetId, array $valeurs): void
    {
        $donnees = [];
        foreach ($valeurs as $a1 => $valeur) {
            $donnees[] = ['range' => $a1, 'majorDimension' => 'ROWS', 'values' => [[$valeur]]];
        }
        $this->call('POST', rawurlencode($spreadsheetId).'/values:batchUpdate', [
            'json' => ['valueInputOption' => 'RAW', 'data' => $donnees],
        ]);
    }

    public function structure(string $spreadsheetId): array
    {
        $donnees = $this->call('GET', rawurlencode($spreadsheetId), [
            'query' => ['fields' => 'sheets(properties(sheetId,title),merges)'],
        ]);
        $feuille = $donnees['sheets'][0] ?? throw new \RuntimeException('The Google Sheet has no sheet.');
        $fusions = [];
        foreach ($feuille['merges'] ?? [] as $f) {
            $fusions[] = [
                'startRowIndex' => (int) ($f['startRowIndex'] ?? 0),
                'endRowIndex' => (int) $f['endRowIndex'],
                'startColumnIndex' => (int) ($f['startColumnIndex'] ?? 0),
                'endColumnIndex' => (int) $f['endColumnIndex'],
            ];
        }

        return [
            'sheetId' => (int) ($feuille['properties']['sheetId'] ?? 0),
            'titre' => (string) $feuille['properties']['title'],
            'fusions' => $fusions,
        ];
    }

    public function create(string $titre): array
    {
        $donnees = $this->call('POST', '', [
            'json' => ['properties' => ['title' => $titre, 'locale' => 'fr_FR', 'timeZone' => 'Europe/Paris']],
        ]);

        return ['id' => $donnees['spreadsheetId'], 'sheetId' => (int) ($donnees['sheets'][0]['properties']['sheetId'] ?? 0)];
    }

    public function copySheet(string $depuis, int $sheetId, string $vers): int
    {
        $donnees = $this->call('POST', rawurlencode($depuis).'/sheets/'.$sheetId.':copyTo', [
            'json' => ['destinationSpreadsheetId' => $vers],
        ]);

        return (int) $donnees['sheetId'];
    }

    public function update(string $spreadsheetId, array $requetes): void
    {
        if ([] !== $requetes) {
            $this->call('POST', rawurlencode($spreadsheetId).':batchUpdate', ['json' => ['requests' => $requetes]]);
        }
    }

    /** @return array<string, mixed> */
    private function call(string $methode, string $chemin, array $options): array
    {
        $url = '' === $chemin ? rtrim(self::API, '/') : self::API.$chemin;

        return $this->httpClient->request($methode, $url, $options + ['auth_bearer' => $this->authorization->accessToken()])->toArray();
    }

    public function write(string $spreadsheetId, string $a1, string $valeur): void
    {
        $this->httpClient->request('PUT', self::API.rawurlencode($spreadsheetId).'/values/'.$a1, [
            'auth_bearer' => $this->authorization->accessToken(),
            'query' => ['valueInputOption' => 'RAW'],
            'json' => ['range' => $a1, 'majorDimension' => 'ROWS', 'values' => [[$valeur]]],
        ])->toArray();
    }
}
