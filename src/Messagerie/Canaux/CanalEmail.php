<?php

namespace App\Messagerie\Canaux;

use App\Entity\Person;
use App\Messagerie\Modeles\EtatDuCanal;
use App\Messagerie\Modeles\ModeleDeMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/** E-mail : le texte part tel quel ; chaque bouton devient un lien personnel. */
final class CanalEmail implements CanalDeMessages
{
    public function code(): string
    {
        return \App\Entity\Person::CHANNEL_EMAIL;
    }

    public function libelle(): string
    {
        return 'E-mail';
    }

    public function estConfigure(): bool
    {
        return true;
    }

    public function erreurDeTexte(ModeleDeMessage $modele, string $texte): string|TranslatableInterface|null
    {
        return null;
    }

    public function publier(ModeleDeMessage $modele, string $texte): string|TranslatableInterface
    {
        return 'E-mail: used from now on.';
    }

    public function etatEstLent(ModeleDeMessage $modele): bool
    {
        return false;
    }

    public function etat(ModeleDeMessage $modele, string $texte): EtatDuCanal
    {
        return new EtatDuCanal('ok', 'Used from now on. Each button becomes a link to a confirmation page.');
    }
}
