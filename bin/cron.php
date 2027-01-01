<?php

/*
 * Scheduled task of the OVH hosting (once an hour at most).
 * In the customer area: Hosting › More › Scheduled tasks - Cron,
 * command "germ/bin/cron.php", language PHP 8.3, every hour.
 *
 * OVH disables the task after 10 error exits in a row: the command only
 * exits with an error if it crashes. The result of each run is shown in
 * Settings.
 */

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require dirname(__DIR__).'/vendor/autoload_runtime.php';

return function (array $context) {
    \assert(\is_string($context['APP_ENV']));
    $application = new Application(new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']));
    // Symfony's Runtime expects the application, not an exit code: it runs it itself.
    $application->setDefaultCommand('germ:synchroniser', true);

    return $application;
};
