<?php

namespace App\Tests\Support;

use App\Entity\Role;

/** Les rôles créés par les migrations. */
final class RolesDeDepart
{
    public static function sono(): Role
    {
        return new Role('sonorisation', 'Sonorisation', 'SONORISATION', 2, 1);
    }

    public static function diaporama(): Role
    {
        return new Role('diaporama', 'Diaporama', 'DIAPORAMA*', 1, 2);
    }

    /** Partage la case du diaporama. */
    public static function video(): Role
    {
        return new Role('video', 'Vidéo', 'DIAPORAMA*', 1, 3);
    }

    /** @return list<Role> */
    public static function tous(): array
    {
        return [self::sono(), self::diaporama(), self::video()];
    }
}
