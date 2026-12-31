<?php

namespace App\Privacy;

use App\Settings\Settings;
use Symfony\Component\Translation\TranslatableMessage;

use function Symfony\Component\Translation\t;

/**
 * Qui répond des données personnelles, et les mentions légales du site
 * (directeur de la publication, hébergeur). Saisi dans les paramètres et non
 * dans le code : le dépôt est public.
 */
final class ContactDetails
{
    public const MAX_LENGTH = 200;

    public function __construct(private readonly Settings $settings)
    {
    }

    public function controller(): string
    {
        return $this->settings->read('confidentialite_responsable') ?? '';
    }

    public function email(): string
    {
        return $this->settings->read('confidentialite_email') ?? '';
    }

    public function address(): string
    {
        return $this->settings->read('confidentialite_adresse') ?? '';
    }

    public function publisher(): string
    {
        return $this->settings->read('mentions_directeur') ?? '';
    }

    public function host(): string
    {
        return $this->settings->read('mentions_hebergeur') ?? '';
    }

    public function hostAddress(): string
    {
        return $this->settings->read('mentions_hebergeur_adresse') ?? '';
    }

    public function hostPhone(): string
    {
        return $this->settings->read('mentions_hebergeur_telephone') ?? '';
    }

    /** Les mentions légales disent aussi qui édite le site : il faut les coordonnées du responsable. */
    public function legalNoticeComplete(): bool
    {
        return $this->isComplete() && '' !== $this->publisher() && '' !== $this->host() && '' !== $this->hostAddress() && '' !== $this->hostPhone();
    }

    /** @return ?string ce qui empêche d'enregistrer */
    public function saveLegalNotice(string $directeur, string $hebergeur, string $hebergeurAdresse, string $hebergeurTelephone): string|TranslatableMessage|null
    {
        $valeurs = [$directeur, $hebergeur, $hebergeurAdresse, $hebergeurTelephone];
        if (\in_array('', $valeurs, true) || max(array_map('mb_strlen', $valeurs)) > self::MAX_LENGTH) {
            return t('Enter the publication director and the host\'s name, address and phone number, in %n% characters at most.', ['%n%' => self::MAX_LENGTH]);
        }
        $this->settings->write('mentions_directeur', $directeur);
        $this->settings->write('mentions_hebergeur', $hebergeur);
        $this->settings->write('mentions_hebergeur_adresse', $hebergeurAdresse);
        $this->settings->write('mentions_hebergeur_telephone', $hebergeurTelephone);

        return null;
    }

    public function isComplete(): bool
    {
        return '' !== $this->controller() && '' !== $this->email() && '' !== $this->address();
    }

    /** @return ?string ce qui empêche d'enregistrer */
    public function save(string $responsable, string $email, string $adresse): string|TranslatableMessage|null
    {
        if ('' === $responsable || '' === $adresse || max(mb_strlen($responsable), mb_strlen($adresse), mb_strlen($email)) > self::MAX_LENGTH) {
            return t('Enter the person responsible and their postal address, in at most %n% characters.', ['%n%' => self::MAX_LENGTH]);
        }
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return 'The e-mail address is not valid.';
        }
        $this->settings->write('confidentialite_responsable', $responsable);
        $this->settings->write('confidentialite_email', $email);
        $this->settings->write('confidentialite_adresse', $adresse);

        return null;
    }
}
