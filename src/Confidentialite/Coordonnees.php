<?php

namespace App\Confidentialite;

use App\Reglages\Reglages;
use Symfony\Component\Translation\TranslatableMessage;

use function Symfony\Component\Translation\t;

/**
 * Qui répond des données personnelles. Saisi dans les paramètres et non dans
 * le code : le dépôt est public.
 */
final class Coordonnees
{
    public const LONGUEUR_MAX = 200;

    public function __construct(private readonly Reglages $reglages)
    {
    }

    public function responsable(): string
    {
        return $this->reglages->lire('confidentialite_responsable') ?? '';
    }

    public function email(): string
    {
        return $this->reglages->lire('confidentialite_email') ?? '';
    }

    public function adresse(): string
    {
        return $this->reglages->lire('confidentialite_adresse') ?? '';
    }

    public function sontCompletes(): bool
    {
        return '' !== $this->responsable() && '' !== $this->email() && '' !== $this->adresse();
    }

    /** @return ?string ce qui empêche d'enregistrer */
    public function enregistrer(string $responsable, string $email, string $adresse): string|TranslatableMessage|null
    {
        if ('' === $responsable || '' === $adresse || max(mb_strlen($responsable), mb_strlen($adresse), mb_strlen($email)) > self::LONGUEUR_MAX) {
            return t('Indiquez le responsable et son adresse postale, en %n% caractères au plus.', ['%n%' => self::LONGUEUR_MAX]);
        }
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return 'L’adresse e-mail n’est pas valable.';
        }
        $this->reglages->ecrire('confidentialite_responsable', $responsable);
        $this->reglages->ecrire('confidentialite_email', $email);
        $this->reglages->ecrire('confidentialite_adresse', $adresse);

        return null;
    }
}
