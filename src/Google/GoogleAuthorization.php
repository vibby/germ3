<?php

namespace App\Google;

use App\Entity\GoogleAccount;
use App\Repository\GoogleAccountRepository;
use App\Settings\Settings;
use App\Support\Values;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OAuth authorization of the Sheets' owner: the application acts with their
 * Google account (reading, writing, copying the quarterly files).
 */
final class GoogleAuthorization
{
    /**
     * drive.file: only the files chosen in the Google picker (Google Picker)
     * and those the application creates.
     */
    public const SCOPES = ['https://www.googleapis.com/auth/drive.file'];
    public const SETTING_ID = 'google_client_id';
    public const SETTING_SECRET = 'google_client_secret';
    public const SETTING_API_KEY = 'google_cle_api';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly GoogleAccountRepository $accounts,
        private readonly EntityManagerInterface $em,
        private readonly Settings $settings,
        #[Autowire('%env(GOOGLE_CLIENT_ID)%')] private readonly string $defaultClientId,
        #[Autowire('%env(GOOGLE_CLIENT_SECRET)%')] private readonly string $defaultClientSecret,
    ) {
    }

    /**
     * Credentials entered in the application; failing that, those of the
     * server configuration (GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET).
     */
    public function clientId(): string
    {
        return $this->settings->read(self::SETTING_ID) ?: $this->defaultClientId;
    }

    private function clientSecret(): string
    {
        return $this->settings->read(self::SETTING_SECRET) ?: $this->defaultClientSecret;
    }

    /** The Google picker's API key: public, restricted to the site in Google Cloud. */
    public function apiKey(): string
    {
        return $this->settings->read(self::SETTING_API_KEY) ?? '';
    }

    public function saveApiKey(string $key): void
    {
        $this->settings->write(self::SETTING_API_KEY, trim($key));
    }

    /** The Google Cloud project number: the start of the client ID, asked for by the picker. */
    public function projectNumber(): string
    {
        return preg_match('/^(\d+)-/', $this->clientId(), $m) ? $m[1] : '';
    }

    public function pickerReady(): bool
    {
        return $this->isConnected() && '' !== $this->apiKey() && '' !== $this->projectNumber();
    }

    public function hasSecret(): bool
    {
        return '' !== $this->clientSecret();
    }

    public function isConfigured(): bool
    {
        return '' !== $this->clientId() && '' !== $this->clientSecret();
    }

    /**
     * Saves new credentials. An empty secret keeps the old one.
     * Changing the client ID disconnects the account: the authorization given
     * to the old client does not hold for the new one.
     */
    public function changeCredentials(string $clientId, string $clientSecret): void
    {
        $clientId = trim($clientId);
        $clientSecret = trim($clientSecret);
        if ($clientId !== $this->clientId()) {
            $this->disconnect();
        }
        $this->settings->write(self::SETTING_ID, $clientId);
        if ('' !== $clientSecret) {
            $this->settings->write(self::SETTING_SECRET, $clientSecret, secret: true);
        }
        $this->cache->delete('google_jeton_acces');
    }

    public function disconnect(): void
    {
        foreach ($this->accounts->findAll() as $tally) {
            $this->em->remove($tally);
        }
        $this->em->flush();
        $this->cache->delete('google_jeton_acces');
    }

    public function isConnected(): bool
    {
        return null !== $this->account();
    }

    public function consentUrl(string $redirectUri, string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES),
            // offline + consent: Google returns a refresh token.
            // select_account: Google asks which account to use, so that it can be changed.
            'access_type' => 'offline',
            'prompt' => 'select_account consent',
            'state' => $state,
        ]);
    }

    /** Exchanges the code received on the way back from Google and keeps the refresh token. */
    public function saveCode(string $code, string $redirectUri): void
    {
        $response = $this->token([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
        ]);
        $refreshToken = Values::string($response, 'refresh_token');
        if ('' === $refreshToken) {
            throw new \RuntimeException('Google did not return a refresh token.');
        }

        $this->disconnect();
        $this->em->persist(new GoogleAccount($refreshToken));
        $this->em->flush();
        $this->cache->delete('google_jeton_acces');
    }

    /** Access token valid for an hour, cached for 50 minutes (cache key kept in French). */
    public function accessToken(): string
    {
        return $this->cache->get('google_jeton_acces', function (ItemInterface $item): string {
            $tally = $this->account() ?? throw new \RuntimeException('The Google account is not connected.');
            $response = $this->token([
                'grant_type' => 'refresh_token',
                'refresh_token' => $tally->getRefreshToken(),
            ]);
            $item->expiresAfter(min(3000, (Values::nullableInt($response, 'expires_in') ?? 3600) - 300));

            return Values::nullableString($response, 'access_token') ?? throw new \RuntimeException('Google did not return an access token.');
        });
    }

    private function account(): ?GoogleAccount
    {
        return $this->accounts->findOneBy([], ['connectedAt' => 'DESC']);
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<string, mixed>
     */
    private function token(array $parameters): array
    {
        $response = $this->httpClient->request('POST', 'https://oauth2.googleapis.com/token', [
            'body' => $parameters + ['client_id' => $this->clientId(), 'client_secret' => $this->clientSecret()],
        ]);

        return Values::map($response->toArray());
    }
}
