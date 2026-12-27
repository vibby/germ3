<?php

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Ouvre une session avec le compte de secours « admin ». */
trait Connexion
{
    private static function connecter(KernelBrowser $client): KernelBrowser
    {
        $secours = static::getContainer()->get('security.user.provider.concrete.secours');
        $client->loginUser($secours->loadUserByIdentifier('admin'), 'main');

        return $client;
    }
}
