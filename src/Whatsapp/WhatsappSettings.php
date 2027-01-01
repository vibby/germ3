<?php

namespace App\Whatsapp;

use App\Settings\Settings;

/** Access to Meta's WhatsApp API, entered in the settings. */
final class WhatsappSettings
{
    public const DEFAULT_TEMPLATE = 'rappel_planning';
    public const LANGUAGE = 'fr';

    /** Template provided by Meta to every account, in English and without parameters: for a first try. */
    public const META_TEMPLATE = 'hello_world';

    public function __construct(private readonly Settings $settings)
    {
    }

    public function numberId(): string
    {
        return $this->settings->read('whatsapp_id_numero') ?? '';
    }

    /** Id of the WhatsApp Business account, which holds the templates. */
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

    /** Secret key of the Meta app, which signs the notifications. */
    public function appSecret(): string
    {
        return $this->settings->read('whatsapp_secret_application') ?? '';
    }

    /** Token made up by the application, to copy at Meta. */
    public function verifyToken(): string
    {
        return $this->settings->read('whatsapp_jeton_verification') ?? '';
    }

    public function canReceive(): bool
    {
        return '' !== $this->appSecret() && '' !== $this->verifyToken();
    }

    /** An empty secret keeps the old one; the verification token is created only once. */
    public function saveReception(string $secret): void
    {
        if ('' !== $secret) {
            $this->settings->write('whatsapp_secret_application', $secret, secret: true);
        }
        if ('' === $this->verifyToken()) {
            $this->settings->write('whatsapp_jeton_verification', bin2hex(random_bytes(20)), secret: true);
        }
    }

    /** An empty token keeps the old one. */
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
