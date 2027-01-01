<?php

namespace App\Map;

use App\Privacy\ContactDetails;
use App\Settings\Settings;
use App\Support\Values;

/**
 * The church's position on the map: the postal address entered in Settings
 * (Privacy policy), geocoded by IGN. The result is kept with the address: it
 * is looked up only on the first display, and again when the address changes.
 * A service that does not answer will be tried again on the next display.
 */
final class Church
{
    private const SETTING = 'eglise_position';

    public function __construct(
        private readonly ContactDetails $contactDetails,
        private readonly Geocoder $geocoder,
        private readonly Settings $settings,
    ) {
    }

    /** @return array{address: string, lat: float, lon: float}|null */
    public function position(): ?array
    {
        $address = trim($this->contactDetails->address());
        if ('' === $address) {
            return null;
        }
        $kept = Values::decode($this->settings->read(self::SETTING) ?? '');
        if (Values::nullableString($kept, 'address') === $address) {
            $lat = Values::float($kept, 'lat');
            $lon = Values::float($kept, 'lon');

            return null === $lat || null === $lon ? null : ['address' => $address, 'lat' => $lat, 'lon' => $lon];
        }
        try {
            $found = $this->geocoder->find($address);
            // The address may start with the association's name: try again with only the lines holding digits (street, postcode).
            if (null === $found) {
                $rows = array_filter(preg_split('/\R|,/u', $address) ?: [], static fn (string $l) => 1 === preg_match('/\d/', $l));
                $found = [] === $rows ? null : $this->geocoder->find(implode(' ', $rows));
            }
        } catch (\RuntimeException) {
            return null;
        }
        $position = null === $found ? null : ['address' => $address, 'lat' => $found['latitude'], 'lon' => $found['longitude']];
        // Kept even when not found, so as not to ask the geocoder again until the address changes.
        $this->settings->write(self::SETTING, (string) json_encode($position ?? ['address' => $address, 'lat' => null, 'lon' => null]));

        return $position;
    }
}
