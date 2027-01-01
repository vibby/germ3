<?php

namespace App\Tests\Support;

use App\Entity\Event;
use App\Entity\Venue;
use App\Entity\Duty;

/** Les lieux, événements et postes créés par les migrations. */
final class PostesDeDepart
{
    public static function worship(): \App\Entity\Event
    {
        return new \App\Entity\Event('Culte du samedi matin', new \App\Entity\Venue('Nantes', 1, true), 0, null, 1);
    }

    public static function soundDuty(?\App\Entity\Event $worship = null): \App\Entity\Duty
    {
        return new \App\Entity\Duty($worship ?? self::worship(), 'sonorisation', 'Sonorisation', 'SONORISATION', 2, 1);
    }

    public static function slideshow(?\App\Entity\Event $worship = null): \App\Entity\Duty
    {
        return new \App\Entity\Duty($worship ?? self::worship(), 'diaporama', 'Diaporama', 'DIAPORAMA*', 1, 2);
    }

    /** Partage la case du diaporama. */
    public static function video(?\App\Entity\Event $worship = null): \App\Entity\Duty
    {
        return new \App\Entity\Duty($worship ?? self::worship(), 'video', 'Vidéo', 'DIAPORAMA*', 1, 3);
    }

    /** @return list<\App\Entity\Duty> les postes seuls, pour lire une grille */
    public static function duties(): array
    {
        return array_values(array_filter(self::all(), fn ($o) => $o instanceof \App\Entity\Duty));
    }

    /** @return list<\App\Entity\Venue|\App\Entity\Event|\App\Entity\Duty> à persister, dans cet ordre */
    public static function all(): array
    {
        $nantes = new \App\Entity\Venue('Nantes', 1, true);
        $northLoire = new \App\Entity\Venue('Nord Loire', 2);
        $brouzils = new \App\Entity\Venue('Les Brouzils', 3);
        $worship = new \App\Entity\Event('Culte du samedi matin', $nantes, 0, null, 1);

        return [
            $nantes, $northLoire, $brouzils,
            $worship,
            new \App\Entity\Event('Samedi après-midi', $nantes, 0, null, 2, 'SABBAT APRÈS-MIDI'),
            new \App\Entity\Event('Dimanche', $nantes, 1, null, 3, 'EN SEMAINE'),
            new \App\Entity\Event('Mercredi soir', $nantes, 4, '19:30', 4, 'MERCREDI*'),
            new \App\Entity\Event('Culte de Nord Loire', $northLoire, 0, null, 5),
            new \App\Entity\Event('Culte des Brouzils', $brouzils, 0, null, 6),
            self::soundDuty($worship), self::slideshow($worship), self::video($worship),
        ];
    }
}
