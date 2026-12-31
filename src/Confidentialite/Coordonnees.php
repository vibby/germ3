<?php

namespace App\Confidentialite;

use App\Reglages\Reglages;
use Symfony\Component\Translation\TranslatableMessage;

use function Symfony\Component\Translation\t;

/**
 * Qui répond des données personnelles, et les mentions légales du site
 * (directeur de la publication, hébergeur). Saisi dans les paramètres et non
 * dans le code : le dépôt est public.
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

    public function directeur(): string
    {
        return $this->reglages->lire('mentions_directeur') ?? '';
    }

    public function hebergeur(): string
    {
        return $this->reglages->lire('mentions_hebergeur') ?? '';
    }

    public function hebergeurAdresse(): string
    {
        return $this->reglages->lire('mentions_hebergeur_adresse') ?? '';
    }

    public function hebergeurTelephone(): string
    {
        return $this->reglages->lire('mentions_hebergeur_telephone') ?? '';
    }

    /** Les mentions légales disent aussi qui édite le site : il faut les coordonnées du responsable. */
    public function mentionsCompletes(): bool
    {
        return $this->sontCompletes() && '' !== $this->directeur() && '' !== $this->hebergeur() && '' !== $this->hebergeurAdresse() && '' !== $this->hebergeurTelephone();
    }

    /** @return ?string ce qui empêche d'enregistrer */
    public function enregistrerMentions(string $directeur, string $hebergeur, string $hebergeurAdresse, string $hebergeurTelephone): string|TranslatableMessage|null
    {
        $valeurs = [$directeur, $hebergeur, $hebergeurAdresse, $hebergeurTelephone];
        if (\in_array('', $valeurs, true) || max(array_map('mb_strlen', $valeurs)) > self::LONGUEUR_MAX) {
            return t('Indiquez le directeur de la publication et le nom, l’adresse et le téléphone de l’hébergeur, en %n% caractères au plus.', ['%n%' => self::LONGUEUR_MAX]);
        }
        $this->reglages->ecrire('mentions_directeur', $directeur);
        $this->reglages->ecrire('mentions_hebergeur', $hebergeur);
        $this->reglages->ecrire('mentions_hebergeur_adresse', $hebergeurAdresse);
        $this->reglages->ecrire('mentions_hebergeur_telephone', $hebergeurTelephone);

        return null;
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
