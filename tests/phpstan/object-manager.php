<?php

// For PHPStan's Doctrine extension: the entity manager of the test kernel (no database connection needed).
use App\Kernel;

require __DIR__.'/../bootstrap.php';

$kernel = new Kernel('test', true);
$kernel->boot();

return $kernel->getContainer()->get('doctrine')->getManager();
