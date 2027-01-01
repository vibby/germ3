<?php

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Ouvre une session avec le compte de secours « admin ». */
trait Connexion
{
    private static function connect(KernelBrowser $client): KernelBrowser
    {
        $rescue = static::getContainer()->get('security.user.provider.concrete.secours');
        $client->loginUser($rescue->loadUserByIdentifier('admin'), 'main');

        return $client;
    }
}
