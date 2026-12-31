<?php

namespace App\Messagerie\Canaux;

use App\Entity\Personne;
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
        return Personne::CANAL_TELEGRAM;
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
        return mb_strlen($texte) > self::TEXTE_MAX ? t('Le texte dépasse %n% caractères.', ['%n%' => self::TEXTE_MAX]) : null;
    }

    public function publier(ModeleDeMessage $modele, string $texte): string|TranslatableInterface
    {
        return $this->estConfigure() ? 'Telegram : utilisé dès maintenant.' : 'Telegram : sera utilisé quand le bot sera relié.';
    }

    public function etatEstLent(ModeleDeMessage $modele): bool
    {
        return false;
    }

    public function etat(ModeleDeMessage $modele, string $texte): EtatDuCanal
    {
        return $this->estConfigure()
            ? new EtatDuCanal('ok', 'Utilisé dès maintenant, avec les mêmes boutons.')
            : new EtatDuCanal('neutre', 'Le bot Telegram n’est pas relié.');
    }
}
