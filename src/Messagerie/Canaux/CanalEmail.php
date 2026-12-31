<?php

namespace App\Messagerie\Canaux;

use App\Entity\Personne;
use App\Messagerie\Modeles\EtatDuCanal;
use App\Messagerie\Modeles\ModeleDeMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/** E-mail : le texte part tel quel ; chaque bouton devient un lien personnel. */
final class CanalEmail implements CanalDeMessages
{
    public function code(): string
    {
        return Personne::CANAL_EMAIL;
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
        return 'E-mail : utilisé dès maintenant.';
    }

    public function etatEstLent(ModeleDeMessage $modele): bool
    {
        return false;
    }

    public function etat(ModeleDeMessage $modele, string $texte): EtatDuCanal
    {
        return new EtatDuCanal('ok', 'Utilisé dès maintenant. Chaque bouton devient un lien vers une page de confirmation.');
    }
}
