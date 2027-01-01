<?php

namespace App\Map;

use App\Entity\Person;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\TranslatableMessage;

use function Symfony\Component\Translation\t;

/**
 * L'adresse postale d'une personne, saisie en trois champs (numéro et rue,
 * code postal, commune), et ses coordonnées GPS. Partagé par la fiche, la
 * page de l'invitation (« Modifier mes réglages ») et la création d'un compte
 * de responsable.
 */
final class Locator
{
    public function __construct(private readonly Geocoder $geocoder, private readonly Towns $towns)
    {
    }

    /**
     * Complète le code postal d'après la commune, ou la commune d'après le
     * code postal, quand un seul des deux est saisi et que l'IGN n'en connaît
     * qu'un. Sinon, dit lequel préciser. Si le service ne répond pas, la
     * saisie reste telle quelle.
     *
     * @param array{rue: string, code_postal: string, commune: string} $input complétée sur place
     *
     * @return array{champ: string, message: string}|null
     */
    public function complete(array &$input, bool $informal = false): ?array
    {
        $postcode = $input['code_postal'];
        $town = $input['commune'];
        if (('' === $postcode) === ('' === $town) || mb_strlen($town) > 100) {
            return null;
        }
        $v = fn (string $formal, string $familiar) => $informal ? $familiar : $formal;
        try {
            if ('' === $postcode) {
                $matches = $this->towns->byName($town);
                if (1 === \count($matches) && 1 === \count($matches[0]['codes_postaux'])) {
                    $input['code_postal'] = $matches[0]['codes_postaux'][0];
                    $input['commune'] = $matches[0]['commune'];

                    return null;
                }

                return match (\count($matches)) {
                    0 => ['champ' => 'commune', 'message' => t($v('The town “%commune%” was not found: check it, or enter the postcode. (formal)', 'The town “%commune%” was not found: check it, or enter the postcode.'), ['%commune%' => $town])],
                    1 => ['champ' => 'code_postal', 'message' => t($v('Several postcodes for %commune% (%codes%): specify it. (formal)', 'Several postcodes for %commune% (%codes%): specify it.'), ['%commune%' => $matches[0]['commune'], '%codes%' => implode(', ', $matches[0]['codes_postaux'])])],
                    default => ['champ' => 'code_postal', 'message' => t($v('Several towns are called %commune%: enter the postcode. (formal)', 'Several towns are called %commune%: enter the postcode.'), ['%commune%' => $town])],
                };
            }
            // Un code postal étranger n'a rien à chercher en France.
            if (!preg_match('/^\d{5}$/', $postcode)) {
                return null;
            }
            $names = $this->towns->byPostcode($postcode);
        } catch (\RuntimeException) {
            return null;
        }
        if (1 === \count($names)) {
            $input['commune'] = $names[0];

            return null;
        }

        return [] === $names
            ? ['champ' => 'code_postal', 'message' => t($v('No town has the postcode %code%: check it, or enter the town. (formal)', 'No town has the postcode %code%: check it, or enter the town.'), ['%code%' => $postcode])]
            : ['champ' => 'commune', 'message' => t($v('Several towns have the postcode %code% (%communes%): specify it. (formal)', 'Several towns have the postcode %code% (%communes%): specify it.'), ['%code%' => $postcode, '%communes%' => implode(', ', $names)])];
    }

    /** @return array{rue: string, code_postal: string, commune: string} */
    public static function input(Request $request): array
    {
        return [
            'rue' => trim((string) $request->request->get('rue')),
            'code_postal' => trim((string) $request->request->get('code_postal')),
            'commune' => trim((string) $request->request->get('commune')),
        ];
    }

    /** @return array{rue: string, code_postal: string, commune: string} */
    public static function fromPerson(?\App\Entity\Person $person): array
    {
        return ['rue' => $person?->getStreet() ?? '', 'code_postal' => $person?->getPostcode() ?? '', 'commune' => $person?->getTown() ?? ''];
    }

    /**
     * @param array{rue: string, code_postal: string, commune: string} $input
     * @param bool $informal les pages des bénévoles tutoient, l'administration vouvoie
     */
    public static function error(array $input, bool $informal = false): ?string
    {
        return match (true) {
            mb_strlen($input['rue']) > 200 => 'Number and street are at most 200 characters.',
            mb_strlen($input['commune']) > 100 => 'The town is at most 100 characters.',
            '' !== $input['code_postal'] && !preg_match('/^[0-9A-Za-z][0-9A-Za-z -]{1,9}$/', $input['code_postal']) => 'This postcode is not valid (for example 44000).',
            '' !== $input['rue'] && ('' === $input['commune'] || '' === $input['code_postal']) => $informal ? 'With the street, also enter the postcode and the town.' : 'With the street, also enter the postcode and the town. (formal)',
            default => null,
        };
    }

    /**
     * Enregistre l'adresse et les coordonnées. Des coordonnées saisies ou
     * corrigées à la main l'emportent. Sinon le géocodeur les cherche : pour
     * une nouvelle adresse, ou quand les champs GPS sont laissés vides. Sans
     * adresse, les anciennes coordonnées s'effacent. Seule l'adresse part au
     * géocodeur, jamais le nom.
     *
     * @param array{rue: string, code_postal: string, commune: string} $input
     * @param ?array{float, float}                                    $gps    les coordonnées saisies, si le formulaire en a
     * @param bool                                                    $withGps le formulaire a des champs GPS
     *
     * @return array{0: string, 1: string|TranslatableMessage}|null un message (type, texte) pour l'administration
     */
    public function locate(\App\Entity\Person $person, array $input, ?array $gps = null, bool $withGps = false): ?array
    {
        $before = [$person->getAddress(), $person->getLatitude(), $person->getLongitude()];
        $person->setAddress($input['rue'], $input['code_postal'], $input['commune']);
        $newAddress = $person->getAddress() !== $before[0];
        if (null !== $gps) {
            $unchanged = null !== $before[1] && round($gps[0], 6) === $before[1] && round($gps[1], 6) === $before[2];
            if (!$unchanged || !$newAddress) {
                $person->locate($gps[0], $gps[1]);

                return null;
            }
            // L'adresse a changé (ou disparu), pas les coordonnées affichées : elles ne valent plus.
        }
        if (null === $person->getAddress()) {
            $person->locate(null, null);

            return null;
        }
        // Sans champs GPS dans le formulaire, des coordonnées déjà connues restent tant que l'adresse ne change pas.
        if (!$newAddress && ($person->hasCoordinates() && (!$withGps || null !== $gps))) {
            return null;
        }
        try {
            $found = $this->geocoder->find($person->getAddress());
        } catch (\RuntimeException) {
            $found = false;
        }
        if (\is_array($found)) {
            $person->locate($found['latitude'], $found['longitude']);

            return ['success', t('GPS coordinates found for “%adresse%”.', ['%adresse%' => $found['libelle']])];
        }
        $person->locate(null, null);

        return ['warning', false === $found
            ? 'The geocoding service does not respond: the GPS coordinates were not found. Save the record again later, or enter them.'
            : 'This address was not found: check it, or enter the GPS coordinates.'];
    }
}
