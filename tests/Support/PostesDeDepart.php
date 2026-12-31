<?php

namespace App\Tests\Support;

use App\Entity\Event;
use App\Entity\Venue;
use App\Entity\Duty;

/** Les lieux, événements et postes créés par les migrations. */
final class PostesDeDepart
{
    public static function culte(): \App\Entity\Event
    {
        return new \App\Entity\Event('Culte du samedi matin', new \App\Entity\Venue('Nantes', 1, true), 0, null, 1);
    }

    public static function sono(?\App\Entity\Event $culte = null): \App\Entity\Duty
    {
        return new \App\Entity\Duty($culte ?? self::culte(), 'sonorisation', 'Sonorisation', 'SONORISATION', 2, 1);
    }

    public static function diaporama(?\App\Entity\Event $culte = null): \App\Entity\Duty
    {
        return new \App\Entity\Duty($culte ?? self::culte(), 'diaporama', 'Diaporama', 'DIAPORAMA*', 1, 2);
    }

    /** Partage la case du diaporama. */
    public static function video(?\App\Entity\Event $culte = null): \App\Entity\Duty
    {
        return new \App\Entity\Duty($culte ?? self::culte(), 'video', 'Vidéo', 'DIAPORAMA*', 1, 3);
    }

    /** @return list<\App\Entity\Duty> les postes seuls, pour lire une grille */
    public static function postes(): array
    {
        return array_values(array_filter(self::tous(), fn ($o) => $o instanceof \App\Entity\Duty));
    }

    /** @return list<\App\Entity\Venue|\App\Entity\Event|\App\Entity\Duty> à persister, dans cet ordre */
    public static function tous(): array
    {
        $nantes = new \App\Entity\Venue('Nantes', 1, true);
        $nordLoire = new \App\Entity\Venue('Nord Loire', 2);
        $brouzils = new \App\Entity\Venue('Les Brouzils', 3);
        $culte = new \App\Entity\Event('Culte du samedi matin', $nantes, 0, null, 1);

        return [
            $nantes, $nordLoire, $brouzils,
            $culte,
            new \App\Entity\Event('Samedi après-midi', $nantes, 0, null, 2, 'SABBAT APRÈS-MIDI'),
            new \App\Entity\Event('Dimanche', $nantes, 1, null, 3, 'EN SEMAINE'),
            new \App\Entity\Event('Mercredi soir', $nantes, 4, '19:30', 4, 'MERCREDI*'),
            new \App\Entity\Event('Culte de Nord Loire', $nordLoire, 0, null, 5),
            new \App\Entity\Event('Culte des Brouzils', $brouzils, 0, null, 6),
            self::sono($culte), self::diaporama($culte), self::video($culte),
        ];
    }
}
