<?php

namespace App\Tests\Support;

use App\Entity\Duty;
use App\Entity\Event;
use App\Entity\Venue;

/** The venues, events and duties created by the migrations. */
final class StartingDuties
{
    public static function worship(): Event
    {
        return new Event('Culte du samedi matin', new Venue('Nantes', 1, true), 0, null, 1);
    }

    public static function soundDuty(?Event $worship = null): Duty
    {
        return new Duty($worship ?? self::worship(), 'sonorisation', 'Sonorisation', 'SONORISATION', 2, 1);
    }

    public static function slideshow(?Event $worship = null): Duty
    {
        return new Duty($worship ?? self::worship(), 'diaporama', 'Diaporama', 'DIAPORAMA*', 1, 2);
    }

    /** Shares the slides cell. */
    public static function video(?Event $worship = null): Duty
    {
        return new Duty($worship ?? self::worship(), 'video', 'Vidéo', 'DIAPORAMA*', 1, 3);
    }

    /** @return list<Duty> the duties alone, to read a grid */
    public static function duties(): array
    {
        return array_values(array_filter(self::all(), fn ($o) => $o instanceof Duty));
    }

    /** @return list<Venue|Event|Duty> to persist, in this order */
    public static function all(): array
    {
        $nantes = new Venue('Nantes', 1, true);
        $northLoire = new Venue('Nord Loire', 2);
        $brouzils = new Venue('Les Brouzils', 3);
        $worship = new Event('Culte du samedi matin', $nantes, 0, null, 1);

        return [
            $nantes, $northLoire, $brouzils,
            $worship,
            new Event('Samedi après-midi', $nantes, 0, null, 2, 'SABBAT APRÈS-MIDI'),
            new Event('Dimanche', $nantes, 1, null, 3, 'EN SEMAINE'),
            new Event('Mercredi soir', $nantes, 4, '19:30', 4, 'MERCREDI*'),
            new Event('Culte de Nord Loire', $northLoire, 0, null, 5),
            new Event('Culte des Brouzils', $brouzils, 0, null, 6),
            self::soundDuty($worship), self::slideshow($worship), self::video($worship),
        ];
    }
}
