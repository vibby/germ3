<?php

namespace App\Google;

use App\Support\Values;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Google Sheets API v4 client, with Symfony's HTTP client. */
final class GoogleSheetsClient implements SheetsClient
{
    private const API = 'https://sheets.googleapis.com/v4/spreadsheets/';

    /** Area read: plenty for 13 Saturdays and the service rows. */
    private const RANGE = 'A1:AZ200';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly GoogleAuthorization $authorization,
    ) {
    }

    public function read(string $spreadsheetId): array
    {
        $data = $this->httpClient->request('GET', self::API.rawurlencode($spreadsheetId).'/values/'.self::RANGE, [
            'auth_bearer' => $this->authorization->accessToken(),
            'query' => [
                'valueRenderOption' => 'UNFORMATTED_VALUE',
                'dateTimeRenderOption' => 'SERIAL_NUMBER',
            ],
        ])->toArray();

        return array_map(static fn (mixed $row) => Values::list($row), Values::list($data, 'values'));
    }

    public function writeMany(string $spreadsheetId, array $values): void
    {
        $data = [];
        foreach ($values as $a1 => $value) {
            $data[] = ['range' => $a1, 'majorDimension' => 'ROWS', 'values' => [[$value]]];
        }
        $this->call('POST', rawurlencode($spreadsheetId).'/values:batchUpdate', [
            'json' => ['valueInputOption' => 'RAW', 'data' => $data],
        ]);
    }

    public function structure(string $spreadsheetId): array
    {
        $data = $this->call('GET', rawurlencode($spreadsheetId), [
            'query' => ['fields' => 'sheets(properties(sheetId,title),merges)'],
        ]);
        $sheet = Values::at($data, 'sheets', 0) ?? throw new \RuntimeException('The Google Sheet has no sheet.');
        $merges = [];
        foreach (Values::list($sheet, 'merges') as $f) {
            $merges[] = [
                'startRowIndex' => Values::int($f, 'startRowIndex'),
                'endRowIndex' => Values::int($f, 'endRowIndex'),
                'startColumnIndex' => Values::int($f, 'startColumnIndex'),
                'endColumnIndex' => Values::int($f, 'endColumnIndex'),
            ];
        }

        return [
            'sheetId' => Values::int($sheet, 'properties', 'sheetId'),
            'title' => Values::string($sheet, 'properties', 'title'),
            'merges' => $merges,
        ];
    }

    public function create(string $title): array
    {
        $data = $this->call('POST', '', [
            'json' => ['properties' => ['title' => $title, 'locale' => 'fr_FR', 'timeZone' => 'Europe/Paris']],
        ]);

        return ['id' => Values::nullableString($data, 'spreadsheetId') ?? throw new \RuntimeException('Google did not give the new Sheet’s id.'), 'sheetId' => Values::int($data, 'sheets', 0, 'properties', 'sheetId')];
    }

    public function copySheet(string $since, int $sheetId, string $to): int
    {
        $data = $this->call('POST', rawurlencode($since).'/sheets/'.$sheetId.':copyTo', [
            'json' => ['destinationSpreadsheetId' => $to],
        ]);

        return Values::nullableInt($data, 'sheetId') ?? throw new \RuntimeException('Google did not give the copied sheet’s id.');
    }

    public function update(string $spreadsheetId, array $requests): void
    {
        if ([] !== $requests) {
            $this->call('POST', rawurlencode($spreadsheetId).':batchUpdate', ['json' => ['requests' => $requests]]);
        }
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, array $options): array
    {
        $url = '' === $path ? rtrim(self::API, '/') : self::API.$path;

        return Values::map($this->httpClient->request($method, $url, $options + ['auth_bearer' => $this->authorization->accessToken()])->toArray());
    }

    public function write(string $spreadsheetId, string $a1, string $value): void
    {
        $this->httpClient->request('PUT', self::API.rawurlencode($spreadsheetId).'/values/'.$a1, [
            'auth_bearer' => $this->authorization->accessToken(),
            'query' => ['valueInputOption' => 'RAW'],
            'json' => ['range' => $a1, 'majorDimension' => 'ROWS', 'values' => [[$value]]],
        ])->toArray();
    }
}
