<?php

/*
 * Tâche planifiée de l'hébergement OVH (une fois par heure au plus).
 * Dans l'espace client : Hébergement › Plus › Tâches planifiées - Cron,
 * commande « germ/bin/cron.php », langage PHP 8.3, toutes les heures.
 */

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

require dirname(__DIR__).'/vendor/autoload_runtime.php';

return function (array $context) {
    $application = new Application(new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']));
    $application->setAutoExit(false);

    return $application->run(new ArrayInput(['command' => 'germ:synchroniser', '--no-interaction' => true]), new ConsoleOutput());
};
