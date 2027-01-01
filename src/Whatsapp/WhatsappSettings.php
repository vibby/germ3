<?php

namespace App\Whatsapp;

use App\Settings\Settings;

/** Accès à l'API WhatsApp de Meta, saisis dans les paramètres. */
final class WhatsappSettings
{
    public const DEFAULT_TEMPLATE = 'rappel_planning';
    public const LANGUAGE = 'fr';

    /** Modèle fourni par Meta à chaque compte, en anglais et sans paramètre : pour un premier essai. */
    public const META_TEMPLATE = 'hello_world';

    public function __construct(private readonly Settings $settings)
    {
    }

    public function numberId(): string
    {
        return $this->settings->read('whatsapp_id_numero') ?? '';
    }

    /** Identifiant du compte WhatsApp Business, qui porte les modèles. */
    public function accountId(): string
    {
        return $this->settings->read('whatsapp_id_compte') ?? '';
    }

    public function token(): string
    {
        return $this->settings->read('whatsapp_jeton') ?? '';
    }

    public function template(): string
    {
        return $this->settings->read('whatsapp_modele') ?: self::DEFAULT_TEMPLATE;
    }

    public function isConfigured(): bool
    {
        return '' !== $this->numberId() && '' !== $this->token();
    }

    public function canManageTemplate(): bool
    {
        return '' !== $this->accountId() && '' !== $this->token() && self::META_TEMPLATE !== $this->template();
    }

    /** Clé secrète de l'application Meta, qui signe les notifications. */
    public function appSecret(): string
    {
        return $this->settings->read('whatsapp_secret_application') ?? '';
    }

    /** Jeton inventé par l'application, à recopier chez Meta. */
    public function verifyToken(): string
    {
        return $this->settings->read('whatsapp_jeton_verification') ?? '';
    }

    public function canReceive(): bool
    {
        return '' !== $this->appSecret() && '' !== $this->verifyToken();
    }

    /** Un secret vide garde l'ancien ; le jeton de vérification est créé une seule fois. */
    public function saveReception(string $secret): void
    {
        if ('' !== $secret) {
            $this->settings->write('whatsapp_secret_application', $secret, secret: true);
        }
        if ('' === $this->verifyToken()) {
            $this->settings->write('whatsapp_jeton_verification', bin2hex(random_bytes(20)), secret: true);
        }
    }

    /** Un jeton vide garde l'ancien. */
    public function save(string $numberId, string $token, string $template, string $accountId = ''): void
    {
        $this->settings->write('whatsapp_id_compte', $accountId);
        $this->settings->write('whatsapp_id_numero', $numberId);
        $this->settings->write('whatsapp_modele', $template);
        if ('' !== $token) {
            $this->settings->write('whatsapp_jeton', $token, secret: true);
        }
    }
}
