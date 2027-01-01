<?php

namespace App\Settings;

use App\Entity\Setting;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Settings stored in the database. Secret values are encrypted with a key
 * derived from APP_SECRET: a copy of the database is not enough to read them.
 */
final class Settings
{
    private const ENCRYPTED_PREFIX = 'chiffre:';

    public function __construct(
        private readonly EntityManagerInterface $em,
        #[Autowire('%kernel.secret%')] private readonly string $appSecret,
    ) {
    }

    public function read(string $name): ?string
    {
        $value = $this->em->find(\App\Entity\Setting::class, $name)?->getValue();
        if (null === $value || !str_starts_with($value, self::ENCRYPTED_PREFIX)) {
            return $value;
        }

        $raw = base64_decode(substr($value, \strlen(self::ENCRYPTED_PREFIX)), true);
        if (false === $raw || \strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key(),
        );

        // Unreadable if APP_SECRET has changed: the value will have to be entered again.
        return false === $plain ? null : $plain;
    }

    public function write(string $name, string $value, bool $secret = false): void
    {
        if ($secret) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $value = self::ENCRYPTED_PREFIX.base64_encode($nonce.sodium_crypto_secretbox($value, $nonce, $this->key()));
        }
        $setting = $this->em->find(\App\Entity\Setting::class, $name);
        if (null === $setting) {
            $this->em->persist(new \App\Entity\Setting($name, $value));
        } else {
            $setting->change($value);
        }
        $this->em->flush();
    }

    /** The value as stored in the database. */
    public function raw(string $name): ?string
    {
        return $this->em->find(\App\Entity\Setting::class, $name)?->getValue();
    }

    private function key(): string
    {
        if ('' === $this->appSecret) {
            throw new \RuntimeException('APP_SECRET doit être défini pour enregistrer un secret.');
        }

        return sodium_crypto_generichash('germ-reglages|'.$this->appSecret, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
