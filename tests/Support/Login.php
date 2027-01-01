<?php

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Opens a session with the "admin" fallback account. */
trait Login
{
    private static function connect(KernelBrowser $client): KernelBrowser
    {
        $rescue = static::getContainer()->get('security.user.provider.concrete.secours');
        $client->loginUser($rescue->loadUserByIdentifier('admin'), 'main');

        return $client;
    }
}
