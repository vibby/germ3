<?php

namespace App\Google;

use App\Entity\GoogleAccount;
use App\Reglages\Reglages;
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
final class AutorisationGoogle
{
    /**
     * drive.file : seulement les fichiers choisis dans le sélecteur Google
     * (Google Picker) et ceux que l'application crée.
     */
    public const PORTEES = ['https://www.googleapis.com/auth/drive.file'];
    public const REGLAGE_ID = 'google_client_id';
    public const REGLAGE_SECRET = 'google_client_secret';
    public const REGLAGE_CLE_API = 'google_cle_api';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly \App\Repository\GoogleAccountRepository $comptes,
        private readonly EntityManagerInterface $em,
        private readonly Reglages $reglages,
        #[Autowire('%env(GOOGLE_CLIENT_ID)%')] private readonly string $clientIdParDefaut,
        #[Autowire('%env(GOOGLE_CLIENT_SECRET)%')] private readonly string $clientSecretParDefaut,
    ) {
    }

    /**
     * Identifiants saisis dans l'application ; à défaut, ceux de la
     * configuration du serveur (GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET).
     */
    public function clientId(): string
    {
        return $this->reglages->lire(self::REGLAGE_ID) ?: $this->clientIdParDefaut;
    }

    private function clientSecret(): string
    {
        return $this->reglages->lire(self::REGLAGE_SECRET) ?: $this->clientSecretParDefaut;
    }

    /** Clé d'API du sélecteur Google : publique, restreinte au site dans Google Cloud. */
    public function cleApi(): string
    {
        return $this->reglages->lire(self::REGLAGE_CLE_API) ?? '';
    }

    public function enregistrerCleApi(string $cle): void
    {
        $this->reglages->ecrire(self::REGLAGE_CLE_API, trim($cle));
    }

    /** Numéro du projet Google Cloud : le début de l'ID client, demandé par le sélecteur. */
    public function numeroDeProjet(): string
    {
        return preg_match('/^(\d+)-/', $this->clientId(), $m) ? $m[1] : '';
    }

    public function selecteurPret(): bool
    {
        return $this->estConnectee() && '' !== $this->cleApi() && '' !== $this->numeroDeProjet();
    }

    public function aUnSecret(): bool
    {
        return '' !== $this->clientSecret();
    }

    public function estConfiguree(): bool
    {
        return '' !== $this->clientId() && '' !== $this->clientSecret();
    }

    /**
     * Enregistre de nouveaux identifiants. Un secret vide garde l'ancien.
     * Changer d'ID client déconnecte le compte : l'autorisation donnée à
     * l'ancien client ne vaut pas pour le nouveau.
     */
    public function changerIdentifiants(string $clientId, string $clientSecret): void
    {
        $clientId = trim($clientId);
        $clientSecret = trim($clientSecret);
        if ($clientId !== $this->clientId()) {
            $this->deconnecter();
        }
        $this->reglages->ecrire(self::REGLAGE_ID, $clientId);
        if ('' !== $clientSecret) {
            $this->reglages->ecrire(self::REGLAGE_SECRET, $clientSecret, secret: true);
        }
        $this->cache->delete('google_jeton_acces');
    }

    public function deconnecter(): void
    {
        foreach ($this->comptes->findAll() as $compte) {
            $this->em->remove($compte);
        }
        $this->em->flush();
        $this->cache->delete('google_jeton_acces');
    }

    public function estConnectee(): bool
    {
        return null !== $this->compte();
    }

    public function urlDeConsentement(string $redirectUri, string $etat): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', self::PORTEES),
            // offline + consent : Google renvoie un jeton de renouvellement.
            // select_account : Google demande quel compte utiliser, pour pouvoir en changer.
            'access_type' => 'offline',
            'prompt' => 'select_account consent',
            'state' => $etat,
        ]);
    }

    /** Échange le code reçu au retour de Google et garde le jeton de renouvellement. */
    public function enregistrerLeCode(string $code, string $redirectUri): void
    {
        $reponse = $this->jeton([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
        ]);
        if (empty($reponse['refresh_token'])) {
            throw new \RuntimeException('Google did not return a refresh token.');
        }

        $this->deconnecter();
        $this->em->persist(new \App\Entity\GoogleAccount($reponse['refresh_token']));
        $this->em->flush();
        $this->cache->delete('google_jeton_acces');
    }

    /** Jeton d'accès valide une heure, gardé en cache 50 minutes. */
    public function jetonAcces(): string
    {
        return $this->cache->get('google_jeton_acces', function (ItemInterface $item): string {
            $compte = $this->compte() ?? throw new \RuntimeException('The Google account is not connected.');
            $reponse = $this->jeton([
                'grant_type' => 'refresh_token',
                'refresh_token' => $compte->getRefreshToken(),
            ]);
            $item->expiresAfter(min(3000, (int) ($reponse['expires_in'] ?? 3600) - 300));

            return $reponse['access_token'];
        });
    }

    private function compte(): ?\App\Entity\GoogleAccount
    {
        return $this->comptes->findOneBy([], ['connectedAt' => 'DESC']);
    }

    /** @return array<string, mixed> */
    private function jeton(array $parametres): array
    {
        $reponse = $this->httpClient->request('POST', 'https://oauth2.googleapis.com/token', [
            'body' => $parametres + ['client_id' => $this->clientId(), 'client_secret' => $this->clientSecret()],
        ]);

        return $reponse->toArray();
    }
}
