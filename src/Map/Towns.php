<?php

namespace App\Map;

/** Links towns and postcodes, to complete a half-entered address. */
interface Towns
{
    /**
     * @return list<array{town: string, postcodes: list<string>}> the towns with this name (namesakes included), empty if none
     *
     * @throws \RuntimeException the service does not answer
     */
    public function byName(string $town): array;

    /**
     * @return list<string> the towns this postcode serves, empty if none
     *
     * @throws \RuntimeException the service does not answer
     */
    public function byPostcode(string $postcode): array;
}
