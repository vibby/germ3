<?php

namespace App\Tests\Support;

use App\Entity\Evenement;
use App\Entity\Lieu;
use App\Entity\Poste;

/** Les lieux, événements et postes créés par les migrations. */
final class PostesDeDepart
{
    public static function culte(): Evenement
    {
        return new Evenement('Culte du samedi matin', new Lieu('Nantes', 1, true), 0, null, 1);
    }

    public static function sono(?Evenement $culte = null): Poste
    {
        return new Poste($culte ?? self::culte(), 'sonorisation', 'Sonorisation', 'SONORISATION', 2, 1);
    }

    public static function diaporama(?Evenement $culte = null): Poste
    {
        return new Poste($culte ?? self::culte(), 'diaporama', 'Diaporama', 'DIAPORAMA*', 1, 2);
    }

    /** Partage la case du diaporama. */
    public static function video(?Evenement $culte = null): Poste
    {
        return new Poste($culte ?? self::culte(), 'video', 'Vidéo', 'DIAPORAMA*', 1, 3);
    }

    /** @return list<Poste> les postes seuls, pour lire une grille */
    public static function postes(): array
    {
        return array_values(array_filter(self::tous(), fn ($o) => $o instanceof Poste));
    }

    /** @return list<Lieu|Evenement|Poste> à persister, dans cet ordre */
    public static function tous(): array
    {
        $nantes = new Lieu('Nantes', 1, true);
        $nordLoire = new Lieu('Nord Loire', 2);
        $brouzils = new Lieu('Les Brouzils', 3);
        $culte = new Evenement('Culte du samedi matin', $nantes, 0, null, 1);

        return [
            $nantes, $nordLoire, $brouzils,
            $culte,
            new Evenement('Samedi après-midi', $nantes, 0, null, 2, 'SABBAT APRÈS-MIDI'),
            new Evenement('Dimanche', $nantes, 1, null, 3, 'EN SEMAINE'),
            new Evenement('Mercredi soir', $nantes, 4, '19:30', 4, 'MERCREDI*'),
            new Evenement('Culte de Nord Loire', $nordLoire, 0, null, 5),
            new Evenement('Culte des Brouzils', $brouzils, 0, null, 6),
            self::sono($culte), self::diaporama($culte), self::video($culte),
        ];
    }
}
