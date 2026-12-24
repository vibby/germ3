<?php

namespace App\Google;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Client de l'API Google Sheets v4, avec le client HTTP de Symfony. */
final class GoogleSheetsClient implements SheetsClient
{
    private const API = 'https://sheets.googleapis.com/v4/spreadsheets/';

    /** Zone lue : largement assez pour 13 samedis et les lignes du culte. */
    private const ZONE = 'A1:AZ200';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly AutorisationGoogle $autorisation,
    ) {
    }

    public function lire(string $spreadsheetId): array
    {
        $donnees = $this->httpClient->request('GET', self::API.rawurlencode($spreadsheetId).'/values/'.self::ZONE, [
            'auth_bearer' => $this->autorisation->jetonAcces(),
            'query' => [
                'valueRenderOption' => 'UNFORMATTED_VALUE',
                'dateTimeRenderOption' => 'SERIAL_NUMBER',
            ],
        ])->toArray();

        return $donnees['values'] ?? [];
    }

    public function ecrire(string $spreadsheetId, string $a1, string $valeur): void
    {
        $this->httpClient->request('PUT', self::API.rawurlencode($spreadsheetId).'/values/'.$a1, [
            'auth_bearer' => $this->autorisation->jetonAcces(),
            'query' => ['valueInputOption' => 'RAW'],
            'json' => ['range' => $a1, 'majorDimension' => 'ROWS', 'values' => [[$valeur]]],
        ])->toArray();
    }
}
