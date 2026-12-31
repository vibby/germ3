<?php

namespace App\Messagerie\Canaux;

use App\Entity\Person;
use App\Messagerie\Modeles\EtatDuCanal;
use App\Messagerie\Modeles\ModeleDeMessage;
use App\Telegram\ReglagesTelegram;
use Symfony\Contracts\Translation\TranslatableInterface;

/** Telegram : le texte et les boutons partent tels quels, sans approbation. */
final class CanalTelegram implements CanalDeMessages
{
    public const TEXTE_MAX = 4096;

    public function __construct(private readonly ReglagesTelegram $reglages)
    {
    }

    public function code(): string
    {
        return \App\Entity\Person::CHANNEL_TELEGRAM;
    }

    public function libelle(): string
    {
        return 'Telegram';
    }

    public function estConfigure(): bool
    {
        return $this->reglages->estConfigure();
    }

    public function erreurDeTexte(ModeleDeMessage $modele, string $texte): string|TranslatableInterface|null
    {
        return mb_strlen($texte) > self::TEXTE_MAX ? t('The text exceeds %n% characters.', ['%n%' => self::TEXTE_MAX]) : null;
    }

    public function publier(ModeleDeMessage $modele, string $texte): string|TranslatableInterface
    {
        return $this->estConfigure() ? 'Telegram: used from now on.' : 'Telegram: will be used once the bot is linked.';
    }

    public function etatEstLent(ModeleDeMessage $modele): bool
    {
        return false;
    }

    public function etat(ModeleDeMessage $modele, string $texte): EtatDuCanal
    {
        return $this->estConfigure()
            ? new EtatDuCanal('ok', 'Used from now on, with the same buttons.')
            : new EtatDuCanal('neutre', 'The Telegram bot is not linked.');
    }
}
