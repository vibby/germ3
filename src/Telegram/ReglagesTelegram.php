<?php

namespace App\Telegram;

use App\Reglages\Reglages;

/** Le bot Telegram du planning, saisi dans les paramètres. */
final class ReglagesTelegram
{
    public function __construct(private readonly Reglages $reglages)
    {
    }

    /** Jeton donné par @BotFather. */
    public function jeton(): string
    {
        return $this->reglages->lire('telegram_jeton') ?? '';
    }

    /** Nom du bot, sans @ (« germ_planning_bot »), lu chez Telegram. */
    public function nomDuBot(): string
    {
        return $this->reglages->lire('telegram_bot') ?? '';
    }

    /** Envoyé par Telegram avec chaque notification, pour prouver qu'elle vient de lui. */
    public function secretWebhook(): string
    {
        return $this->reglages->lire('telegram_secret_webhook') ?? '';
    }

    public function estConfigure(): bool
    {
        return '' !== $this->jeton() && '' !== $this->nomDuBot() && '' !== $this->secretWebhook();
    }

    /** Lien qui ouvre le bot et lui transmet ce jeton (« /start jeton »). */
    public function lienDeDemarrage(string $jeton): string
    {
        return sprintf('https://t.me/%s?start=%s', $this->nomDuBot(), $jeton);
    }

    public function enregistrer(string $jeton, string $nomDuBot, string $secret): void
    {
        $this->reglages->ecrire('telegram_jeton', $jeton, secret: true);
        $this->reglages->ecrire('telegram_bot', $nomDuBot);
        $this->reglages->ecrire('telegram_secret_webhook', $secret, secret: true);
    }

    public function oublier(): void
    {
        foreach (['telegram_jeton', 'telegram_bot', 'telegram_secret_webhook'] as $nom) {
            $this->reglages->ecrire($nom, '');
        }
    }
}
