<?php

namespace App\Google;

use App\Entity\GoogleAccount;
use App\Settings\Settings;
use App\Repository\GoogleAccountRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Autorisation OAuth du propriétaire des Sheets : l'application agit avec son
 * compte Google (lecture, écriture, plus tard copie des fichiers trimestriels).
 */
final class GoogleAuthorization
{
    /**
     * drive.file : seulement les fichiers choisis dans le sélecteur Google
     * (Google Picker) et ceux que l'application crée.
     */
    public const SCOPES = ['https://www.googleapis.com/auth/drive.file'];
    public const SETTING_ID = 'google_client_id';
    public const SETTING_SECRET = 'google_client_secret';
    public const SETTING_API_KEY = 'google_cle_api';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly \App\Repository\GoogleAccountRepository $accounts,
        private readonly EntityManagerInterface $em,
        private readonly Settings $settings,
        #[Autowire('%env(GOOGLE_CLIENT_ID)%')] private readonly string $defaultClientId,
        #[Autowire('%env(GOOGLE_CLIENT_SECRET)%')] private readonly string $defaultClientSecret,
    ) {
    }

    /**
     * Identifiants saisis dans l'application ; à défaut, ceux de la
     * configuration du serveur (GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET).
     */
    public function clientId(): string
    {
        return $this->settings->read(self::SETTING_ID) ?: $this->defaultClientId;
    }

    private function clientSecret(): string
    {
        return $this->settings->read(self::SETTING_SECRET) ?: $this->defaultClientSecret;
    }

    /** Clé d'API du sélecteur Google : publique, restreinte au site dans Google Cloud. */
    public function apiKey(): string
    {
        return $this->settings->read(self::SETTING_API_KEY) ?? '';
    }

    public function saveApiKey(string $key): void
    {
        $this->settings->write(self::SETTING_API_KEY, trim($key));
    }

    /** Numéro du projet Google Cloud : le début de l'ID client, demandé par le sélecteur. */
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
     * Enregistre de nouveaux identifiants. Un secret vide garde l'ancien.
     * Changer d'ID client déconnecte le compte : l'autorisation donnée à
     * l'ancien client ne vaut pas pour le nouveau.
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
            // offline + consent : Google renvoie un jeton de renouvellement.
            // select_account : Google demande quel compte utiliser, pour pouvoir en changer.
            'access_type' => 'offline',
            'prompt' => 'select_account consent',
            'state' => $state,
        ]);
    }

    /** Échange le code reçu au retour de Google et garde le jeton de renouvellement. */
    public function saveCode(string $code, string $redirectUri): void
    {
        $response = $this->token([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
        ]);
        if (empty($response['refresh_token'])) {
            throw new \RuntimeException('Google did not return a refresh token.');
        }

        $this->disconnect();
        $this->em->persist(new \App\Entity\GoogleAccount($response['refresh_token']));
        $this->em->flush();
        $this->cache->delete('google_jeton_acces');
    }

    /** Jeton d'accès valide une heure, gardé en cache 50 minutes. */
    public function accessToken(): string
    {
        return $this->cache->get('google_jeton_acces', function (ItemInterface $item): string {
            $tally = $this->account() ?? throw new \RuntimeException('The Google account is not connected.');
            $response = $this->token([
                'grant_type' => 'refresh_token',
                'refresh_token' => $tally->getRefreshToken(),
            ]);
            $item->expiresAfter(min(3000, (int) ($response['expires_in'] ?? 3600) - 300));

            return $response['access_token'];
        });
    }

    private function account(): ?\App\Entity\GoogleAccount
    {
        return $this->accounts->findOneBy([], ['connectedAt' => 'DESC']);
    }

    /** @return array<string, mixed> */
    private function token(array $parameters): array
    {
        $response = $this->httpClient->request('POST', 'https://oauth2.googleapis.com/token', [
            'body' => $parameters + ['client_id' => $this->clientId(), 'client_secret' => $this->clientSecret()],
        ]);

        return $response->toArray();
    }
}
