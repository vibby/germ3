<?php

namespace App\Google;

use App\Entity\CompteGoogle;
use App\Repository\CompteGoogleRepository;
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
    public const PORTEES = ['https://www.googleapis.com/auth/spreadsheets'];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly CompteGoogleRepository $comptes,
        private readonly EntityManagerInterface $em,
        #[Autowire('%env(GOOGLE_CLIENT_ID)%')] private readonly string $clientId,
        #[Autowire('%env(GOOGLE_CLIENT_SECRET)%')] private readonly string $clientSecret,
    ) {
    }

    public function estConfiguree(): bool
    {
        return '' !== $this->clientId && '' !== $this->clientSecret;
    }

    public function estConnectee(): bool
    {
        return null !== $this->compte();
    }

    public function urlDeConsentement(string $redirectUri, string $etat): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', self::PORTEES),
            // offline + consent : Google renvoie un jeton de renouvellement.
            'access_type' => 'offline',
            'prompt' => 'consent',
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
            throw new \RuntimeException('Google n’a pas renvoyé de jeton de renouvellement.');
        }

        foreach ($this->comptes->findAll() as $ancien) {
            $this->em->remove($ancien);
        }
        $this->em->persist(new CompteGoogle($reponse['refresh_token']));
        $this->em->flush();
        $this->cache->delete('google_jeton_acces');
    }

    /** Jeton d'accès valide une heure, gardé en cache 50 minutes. */
    public function jetonAcces(): string
    {
        return $this->cache->get('google_jeton_acces', function (ItemInterface $item): string {
            $compte = $this->compte() ?? throw new \RuntimeException('Le compte Google n’est pas connecté.');
            $reponse = $this->jeton([
                'grant_type' => 'refresh_token',
                'refresh_token' => $compte->getJetonDeRenouvellement(),
            ]);
            $item->expiresAfter(min(3000, (int) ($reponse['expires_in'] ?? 3600) - 300));

            return $reponse['access_token'];
        });
    }

    private function compte(): ?CompteGoogle
    {
        return $this->comptes->findOneBy([], ['connecteLe' => 'DESC']);
    }

    /** @return array<string, mixed> */
    private function jeton(array $parametres): array
    {
        $reponse = $this->httpClient->request('POST', 'https://oauth2.googleapis.com/token', [
            'body' => $parametres + ['client_id' => $this->clientId, 'client_secret' => $this->clientSecret],
        ]);

        return $reponse->toArray();
    }
}
