<?php

namespace App\Planning\Synchronisation;

final class Rapport
{
    /** @var list<Changement> */
    public array $changements = [];

    /** @var list<string> */
    public array $alertes = [];

    public int $cellulesLues = 0;

    public bool $premiereSynchro = false;
}
