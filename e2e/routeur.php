<?php

// PHP's built-in server: the files of public/ as they are, the rest through Symfony.
// It does not copy the environment into $_SERVER: without that, Symfony would take the database from .env.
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
