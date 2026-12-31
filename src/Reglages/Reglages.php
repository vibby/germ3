<?php

namespace App\Reglages;

use App\Entity\Setting;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Réglages enregistrés en base. Les valeurs secrètes sont chiffrées avec une
 * clé tirée d'APP_SECRET : une copie de la base ne suffit pas à les lire.
 */
final class Reglages
{
    private const PREFIXE_CHIFFRE = 'chiffre:';

    public function __construct(
        private readonly EntityManagerInterface $em,
        #[Autowire('%kernel.secret%')] private readonly string $secretApplication,
    ) {
    }

    public function lire(string $nom): ?string
    {
        $valeur = $this->em->find(\App\Entity\Setting::class, $nom)?->getValue();
        if (null === $valeur || !str_starts_with($valeur, self::PREFIXE_CHIFFRE)) {
            return $valeur;
        }

        $brut = base64_decode(substr($valeur, \strlen(self::PREFIXE_CHIFFRE)), true);
        if (false === $brut || \strlen($brut) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $clair = sodium_crypto_secretbox_open(
            substr($brut, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($brut, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->cle(),
        );

        // Illisible si APP_SECRET a changé : il faudra ressaisir la valeur.
        return false === $clair ? null : $clair;
    }

    public function ecrire(string $nom, string $valeur, bool $secret = false): void
    {
        if ($secret) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $valeur = self::PREFIXE_CHIFFRE.base64_encode($nonce.sodium_crypto_secretbox($valeur, $nonce, $this->cle()));
        }
        $reglage = $this->em->find(\App\Entity\Setting::class, $nom);
        if (null === $reglage) {
            $this->em->persist(new \App\Entity\Setting($nom, $valeur));
        } else {
            $reglage->change($valeur);
        }
        $this->em->flush();
    }

    /** La valeur telle qu'elle est stockée en base. */
    public function brut(string $nom): ?string
    {
        return $this->em->find(\App\Entity\Setting::class, $nom)?->getValue();
    }

    private function cle(): string
    {
        if ('' === $this->secretApplication) {
            throw new \RuntimeException('APP_SECRET doit être défini pour enregistrer un secret.');
        }

        return sodium_crypto_generichash('germ-reglages|'.$this->secretApplication, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
