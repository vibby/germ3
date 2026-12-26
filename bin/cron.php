<?php

/*
 * Tâche planifiée de l'hébergement OVH (une fois par heure au plus).
 * Dans l'espace client : Hébergement › Plus › Tâches planifiées - Cron,
 * commande « germ/bin/cron.php », langage PHP 8.3, toutes les heures.
 *
 * OVH désactive la tâche après 10 sorties en erreur d'affilée : la commande
 * ne sort en erreur que si elle plante. Le résultat de chaque passage est
 * affiché dans Paramètres.
 */

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require dirname(__DIR__).'/vendor/autoload_runtime.php';

return function (array $context) {
    $application = new Application(new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']));
    // Le Runtime de Symfony attend l'application, pas un code de sortie : il la lance lui-même.
    $application->setDefaultCommand('germ:synchroniser', true);

    return $application;
};
