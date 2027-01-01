<?php

// For PHPStan's Symfony extension: the console application, to know the commands' arguments and options.
use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require __DIR__.'/../bootstrap.php';

return new Application(new Kernel('test', true));
