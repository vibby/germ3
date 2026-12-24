<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * Un dossier de cache par version déployée.
     *
     * L'hébergement OVH Perso n'a pas d'accès SSH : on ne peut pas vider le
     * cache après un envoi par FTP. Le déploiement écrit donc un fichier
     * REVISION, et chaque version compile son propre cache.
     */
    public function getCacheDir(): string
    {
        $revision = $this->getProjectDir().'/REVISION';
        $suffix = is_file($revision) ? '-'.preg_replace('/[^a-z0-9]/i', '', trim((string) file_get_contents($revision))) : '';

        return parent::getCacheDir().$suffix;
    }
}
