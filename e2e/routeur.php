<?php

// Serveur intégré de PHP : les fichiers de public/ tels quels, le reste par Symfony.
// Il ne recopie pas l'environnement dans $_SERVER : sans cela, Symfony prendrait la base de .env.
foreach (['APP_ENV', 'APP_DEBUG', 'DATABASE_URL'] as $name) {
    if (false !== ($value = getenv($name))) {
        $_SERVER[$name] = $_ENV[$name] = $value;
    }
}
if ('/' !== ($path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) && is_file(dirname(__DIR__).'/public'.$path)) {
    return false;
}
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__).'/public/index.php';
require dirname(__DIR__).'/public/index.php';
