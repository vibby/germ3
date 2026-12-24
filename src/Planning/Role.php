<?php

namespace App\Planning;

/**
 * Rôles couverts par la première version : l'équipe technique du culte.
 */
enum Role: string
{
    case Sonorisation = 'sonorisation';
    case ProjectionVideo = 'projection_video';

    public function libelle(): string
    {
        return match ($this) {
            self::Sonorisation => 'Sonorisation',
            self::ProjectionVideo => 'Projection / vidéo',
        };
    }

    /** Nombre de personnes attendues chaque samedi. */
    public function places(): int
    {
        return 2;
    }

    /** Reconnaît la ligne du Sheet à son libellé normalisé (colonne B). */
    public function motif(): string
    {
        return match ($this) {
            self::Sonorisation => '/^SONORISATION$/',
            self::ProjectionVideo => '/^DIAPORAMA/',
        };
    }

    public static function depuisLibelle(string $libelleNormalise): ?self
    {
        foreach (self::cases() as $role) {
            if (preg_match($role->motif(), $libelleNormalise)) {
                return $role;
            }
        }

        return null;
    }
}
