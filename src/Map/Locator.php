<?php

namespace App\Map;

use App\Entity\Person;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\TranslatableMessage;

use function Symfony\Component\Translation\t;

/**
 * A person's postal address, entered in three fields (number and street,
 * postcode, town), and their GPS coordinates. Shared by the record, the
 * invitation page ("Change my settings") and the creation of a coordinator
 * account.
 */
final class Locator
{
    public function __construct(private readonly Geocoder $geocoder, private readonly Towns $towns)
    {
    }

    /**
     * Completes the postcode from the town, or the town from the postcode,
     * when only one of them is entered and IGN knows only one. Otherwise,
     * says which one to specify. If the service does not answer, the input
     * stays as it is.
     *
     * @param array{street: string, postcode: string, town: string} $input completed in place
     *
     * @return array{field: string, message: TranslatableMessage}|null
     */
    public function complete(array &$input, bool $informal = false): ?array
    {
        $postcode = $input['postcode'];
        $town = $input['town'];
        if (('' === $postcode) === ('' === $town) || mb_strlen($town) > 100) {
            return null;
        }
        $v = fn (string $formal, string $familiar) => $informal ? $familiar : $formal;
        try {
            if ('' === $postcode) {
                $matches = $this->towns->byName($town);
                if (1 === \count($matches) && 1 === \count($matches[0]['postcodes'])) {
                    $input['postcode'] = $matches[0]['postcodes'][0];
                    $input['town'] = $matches[0]['town'];

                    return null;
                }

                return match (\count($matches)) {
                    0 => ['field' => 'town', 'message' => t($v('The town “%town%” was not found: check it, or enter the postcode. (formal)', 'The town “%town%” was not found: check it, or enter the postcode.'), ['%town%' => $town])],
                    1 => ['field' => 'postcode', 'message' => t($v('Several postcodes for %town% (%codes%): specify it. (formal)', 'Several postcodes for %town% (%codes%): specify it.'), ['%town%' => $matches[0]['town'], '%codes%' => implode(', ', $matches[0]['postcodes'])])],
                    default => ['field' => 'postcode', 'message' => t($v('Several towns are called %town%: enter the postcode. (formal)', 'Several towns are called %town%: enter the postcode.'), ['%town%' => $town])],
                };
            }
            // A foreign postcode has nothing to look for in France.
            if (!preg_match('/^\d{5}$/', $postcode)) {
                return null;
            }
            $names = $this->towns->byPostcode($postcode);
        } catch (\RuntimeException) {
            return null;
        }
        if (1 === \count($names)) {
            $input['town'] = $names[0];

            return null;
        }

        return [] === $names
            ? ['field' => 'postcode', 'message' => t($v('No town has the postcode %code%: check it, or enter the town. (formal)', 'No town has the postcode %code%: check it, or enter the town.'), ['%code%' => $postcode])]
            : ['field' => 'town', 'message' => t($v('Several towns have the postcode %code% (%towns%): specify it. (formal)', 'Several towns have the postcode %code% (%towns%): specify it.'), ['%code%' => $postcode, '%towns%' => implode(', ', $names)])];
    }

    /** @return array{street: string, postcode: string, town: string} */
    public static function input(Request $request): array
    {
        return [
            'street' => trim((string) $request->request->get('street')),
            'postcode' => trim((string) $request->request->get('postcode')),
            'town' => trim((string) $request->request->get('town')),
        ];
    }

    /** @return array{street: string, postcode: string, town: string} */
    public static function fromPerson(?Person $person): array
    {
        return ['street' => $person?->getStreet() ?? '', 'postcode' => $person?->getPostcode() ?? '', 'town' => $person?->getTown() ?? ''];
    }

    /**
     * @param array{street: string, postcode: string, town: string} $input
     * @param bool                                                  $informal volunteers' pages use "tu", the administration uses "vous"
     */
    public static function error(array $input, bool $informal = false): ?string
    {
        return match (true) {
            mb_strlen($input['street']) > 200 => 'Number and street are at most 200 characters.',
            mb_strlen($input['town']) > 100 => 'The town is at most 100 characters.',
            '' !== $input['postcode'] && !preg_match('/^[0-9A-Za-z][0-9A-Za-z -]{1,9}$/', $input['postcode']) => 'This postcode is not valid (for example 44000).',
            '' !== $input['street'] && ('' === $input['town'] || '' === $input['postcode']) => $informal ? 'With the street, also enter the postcode and the town.' : 'With the street, also enter the postcode and the town. (formal)',
            default => null,
        };
    }

    /**
     * Saves the address and the coordinates. Coordinates entered or corrected
     * by hand win. Otherwise the geocoder looks for them: for a new address,
     * or when the GPS fields are left empty. Without an address, the old
     * coordinates are erased. Only the address goes to the geocoder, never the
     * name.
     *
     * @param array{street: string, postcode: string, town: string} $input
     * @param ?array{float, float}                                  $gps     the coordinates entered, if the form has them
     * @param bool                                                  $withGps the form has GPS fields
     *
     * @return array{0: string, 1: string|TranslatableMessage}|null a message (type, text) for the administration
     */
    public function locate(Person $person, array $input, ?array $gps = null, bool $withGps = false): ?array
    {
        $before = [$person->getAddress(), $person->getLatitude(), $person->getLongitude()];
        $person->setAddress($input['street'], $input['postcode'], $input['town']);
        $newAddress = $person->getAddress() !== $before[0];
        if (null !== $gps) {
            $unchanged = null !== $before[1] && round($gps[0], 6) === $before[1] && round($gps[1], 6) === $before[2];
            if (!$unchanged || !$newAddress) {
                $person->locate($gps[0], $gps[1]);

                return null;
            }
            // The address has changed (or disappeared), not the coordinates shown: they no longer hold.
        }
        if (null === $person->getAddress()) {
            $person->locate(null, null);

            return null;
        }
        // Without GPS fields in the form, coordinates already known stay as long as the address does not change
        // (with coordinates entered, the address has changed to come this far).
        if (!$newAddress && $person->hasCoordinates() && !$withGps) {
            return null;
        }
        try {
            $found = $this->geocoder->find($person->getAddress());
        } catch (\RuntimeException) {
            $found = false;
        }
        if (\is_array($found)) {
            $person->locate($found['latitude'], $found['longitude']);

            return ['success', t('GPS coordinates found for “%address%”.', ['%address%' => $found['label']])];
        }
        $person->locate(null, null);

        return ['warning', false === $found
            ? 'The geocoding service does not respond: the GPS coordinates were not found. Save the record again later, or enter them.'
            : 'This address was not found: check it, or enter the GPS coordinates.'];
    }
}
