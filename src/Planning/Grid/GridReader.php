<?php

namespace App\Planning\Grid;

use App\Entity\Event;
use App\Entity\Duty;

/**
 * Lit la grille d'un Sheet trimestriel : un samedi par colonne, un poste par
 * ligne, libellé du poste en colonne B.
 *
 * Les lignes sont repérées par leur libellé et les colonnes par leur date,
 * jamais par leur position : un responsable peut insérer une ligne ou une
 * colonne sans rien casser.
 */
final class GridReader
{
    /**
     * Ligne qui ferme la partie « culte du samedi matin », même sans événement
     * pour la section qui suit : les programmes (sainte cène…) sont lus au-dessus.
     */
    private const SERVICE_END = '/^(SABBAT APRES-MIDI|EN SEMAINE)/';

    private const PROGRAMS = [
        'sainte_cene' => '/COMMUNION|SAINTE CENE/',
        'retraite' => '/RETRAITE/',
    ];

    /**
     * @param list<list<mixed>> $values lignes du Sheet, telles que les renvoie l'API
     *                                   (valueRenderOption=UNFORMATTED_VALUE, dates en numéros de série)
     * @param list<\App\Entity\Duty>        $duties   postes dont on lit la ligne
     */
    public function read(array $values, array $duties): ReadGrid
    {
        [$dateRow, $columns] = $this->findDates($values);

        /** @var array<int, \App\Entity\Event> $events */
        $events = [];
        foreach ($duties as $duty) {
            $events[spl_object_id($duty->getEvent())] = $duty->getEvent();
        }

        $rows = [];
        $worshipRows = [];
        // La section en cours : null en haut du Sheet, puis l'événement dont la ligne
        // ouvre la section, ou false après la fin du culte dans une section inconnue.
        $section = null;
        for ($l = $dateRow + 1, $n = \count($values); $l < $n; ++$l) {
            $label = $values[$l][1] ?? null;
            if (!\is_string($label) || '' === trim($label)) {
                continue;
            }
            $normalized = Text::label($label);
            $opens = array_values(array_filter($events, fn (\App\Entity\Event $e) => $e->opensItsSection($normalized)));
            if ([] !== $opens) {
                $section = $opens[0];
            } elseif (null === $section && 1 === preg_match(self::SERVICE_END, $normalized)) {
                $section = false;
            }
            if (null === $section) {
                $worshipRows[] = $l;
            }
            foreach ($duties as $duty) {
                $inItsSection = null === $duty->getEvent()->getSection()
                    ? null === $section
                    : $section instanceof \App\Entity\Event && $section->sameSectionAs($duty->getEvent());
                if ($inItsSection && $duty->matches($normalized)) {
                    // Bloc « EN SEMAINE », « MERCREDI » : la ligne du libellé porte les dates
                    // de l'événement, les noms sont sur la ligne d'en dessous.
                    $rows[$duty->getKey()] ??= $this->hasDates($values[$l], $columns) ? $l + 1 : $l;
                }
            }
        }

        $cells = [];
        foreach ($rows as $key => $l) {
            foreach ($columns as $date => $c) {
                $value = $values[$l][$c] ?? '';
                $cells[$key][$date] = \is_string($value) ? $value : (string) $value;
            }
        }

        $programmes = [];
        foreach ($worshipRows as $l) {
            foreach ($columns as $date => $c) {
                $value = $values[$l][$c] ?? null;
                if (!\is_string($value)) {
                    continue;
                }
                foreach (self::PROGRAMS as $programme => $reason) {
                    if (preg_match($reason, Text::label($value)) && !\in_array($programme, $programmes[$date] ?? [], true)) {
                        $programmes[$date][] = $programme;
                    }
                }
            }
        }
        ksort($programmes);

        return new ReadGrid($columns, $rows, $cells, $programmes);
    }

    /** @param array<string, int> $columns */
    private function hasDates(array $row, array $columns): bool
    {
        $dates = 0;
        foreach ($columns as $c) {
            $value = $row[$c] ?? null;
            $dates += (\is_int($value) || \is_float($value)) && $value >= 36526 && $value <= 73051 ? 1 : 0;
        }

        return $dates >= 2;
    }

    /**
     * La première ligne qui contient des dates : celle des samedis.
     *
     * @return array{int, array<string, int>} indice de ligne, date => indice de colonne
     */
    public function findDates(array $values): array
    {
        foreach ($values as $l => $row) {
            $dates = [];
            foreach ($row as $c => $value) {
                // Entre 2000 et 2100 : une date sous forme de numéro de série.
                if ((\is_int($value) || \is_float($value)) && $value >= 36526 && $value <= 73051) {
                    $dates[self::dateFromSerial($value)] = $c;
                }
            }
            if (\count($dates) >= 2) {
                return [$l, $dates];
            }
        }

        throw new \RuntimeException('No row of dates found in the Sheet.');
    }

    public static function serialFromDate(string $date): int
    {
        return (int) (new \DateTimeImmutable('1899-12-30'))->diff(new \DateTimeImmutable($date))->days;
    }

    public static function dateFromSerial(int|float $serial): string
    {
        return (new \DateTimeImmutable('1899-12-30'))->modify(sprintf('+%d days', (int) $serial))->format('Y-m-d');
    }
}
