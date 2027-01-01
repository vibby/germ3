<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * One cache folder per deployed version.
     *
     * OVH Perso hosting has no SSH access: the cache cannot be cleared after an
     * FTP upload. So the deployment writes a REVISION file, and each version
     * compiles its own cache.
     */
    public function getCacheDir(): string
    {
        $revision = $this->getProjectDir().'/REVISION';
        $suffix = is_file($revision) ? '-'.preg_replace('/[^a-z0-9]/i', '', trim((string) file_get_contents($revision))) : '';

        return parent::getCacheDir().$suffix;
    }
}
