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
    public function saveLegalNotice(string $director, string $host, string $hostAddress, string $hostPhone): string|TranslatableMessage|null
    {
        $values = [$director, $host, $hostAddress, $hostPhone];
        if (\in_array('', $values, true) || max(array_map('mb_strlen', $values)) > self::MAX_LENGTH) {
            return t('Enter the publication director and the host\'s name, address and phone number, in %n% characters at most.', ['%n%' => self::MAX_LENGTH]);
        }
        $this->settings->write('mentions_directeur', $director);
        $this->settings->write('mentions_hebergeur', $host);
        $this->settings->write('mentions_hebergeur_adresse', $hostAddress);
        $this->settings->write('mentions_hebergeur_telephone', $hostPhone);

        return null;
    }

    public function isComplete(): bool
    {
        return '' !== $this->controller() && '' !== $this->email() && '' !== $this->address();
    }

    /** @return ?string ce qui empêche d'enregistrer */
    public function save(string $coordinator, string $email, string $address): string|TranslatableMessage|null
    {
        if ('' === $coordinator || '' === $address || max(mb_strlen($coordinator), mb_strlen($address), mb_strlen($email)) > self::MAX_LENGTH) {
            return t('Enter the person responsible and their postal address, in at most %n% characters.', ['%n%' => self::MAX_LENGTH]);
        }
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return 'The e-mail address is not valid.';
        }
        $this->settings->write('confidentialite_responsable', $coordinator);
        $this->settings->write('confidentialite_email', $email);
        $this->settings->write('confidentialite_adresse', $address);

        return null;
    }
}
