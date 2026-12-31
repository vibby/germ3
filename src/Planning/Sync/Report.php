<?php

namespace App\Planning\Sync;

final class Report
{
    /** @var list<Change> */
    public array $changes = [];

    /** @var list<string> */
    public array $alerts = [];

    public int $cellsRead = 0;

    public bool $firstSync = false;
}
