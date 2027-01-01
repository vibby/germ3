<?php

namespace App\Map;

/** Finds the GPS coordinates of a postal address. */
interface Geocoder
{
    /**
     * @return array{latitude: float, longitude: float, label: string}|null null if the address is not found
     *
     * @throws \RuntimeException the service does not answer
     */
    public function find(string $address): ?array;
}
