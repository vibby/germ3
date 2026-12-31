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
     * @param list<list<mixed>> $valeurs lignes du Sheet, telles que les renvoie l'API
     *                                   (valueRenderOption=UNFORMATTED_VALUE, dates en numéros de série)
     * @param list<\App\Entity\Duty>        $postes   postes dont on lit la ligne
     */
    public function read(array $valeurs, array $postes): ReadGrid
    {
        [$ligneDates, $colonnes] = $this->findDates($valeurs);

        /** @var array<int, \App\Entity\Event> $evenements */
        $evenements = [];
        foreach ($postes as $poste) {
            $evenements[spl_object_id($poste->getEvent())] = $poste->getEvent();
        }

        $lignes = [];
        $lignesCulte = [];
        // La section en cours : null en haut du Sheet, puis l'événement dont la ligne
        // ouvre la section, ou false après la fin du culte dans une section inconnue.
        $section = null;
        for ($l = $ligneDates + 1, $n = \count($valeurs); $l < $n; ++$l) {
            $libelle = $valeurs[$l][1] ?? null;
            if (!\is_string($libelle) || '' === trim($libelle)) {
                continue;
            }
            $norme = Text::label($libelle);
            $ouvre = array_values(array_filter($evenements, fn (\App\Entity\Event $e) => $e->opensItsSection($norme)));
            if ([] !== $ouvre) {
                $section = $ouvre[0];
            } elseif (null === $section && 1 === preg_match(self::SERVICE_END, $norme)) {
                $section = false;
            }
            if (null === $section) {
                $lignesCulte[] = $l;
            }
            foreach ($postes as $poste) {
                $dansSaSection = null === $poste->getEvent()->getSection()
                    ? null === $section
                    : $section instanceof \App\Entity\Event && $section->sameSectionAs($poste->getEvent());
                if ($dansSaSection && $poste->matches($norme)) {
                    // Bloc « EN SEMAINE », « MERCREDI » : la ligne du libellé porte les dates
                    // de l'événement, les noms sont sur la ligne d'en dessous.
                    $lignes[$poste->getKey()] ??= $this->hasDates($valeurs[$l], $colonnes) ? $l + 1 : $l;
                }
            }
        }

        $cellules = [];
        foreach ($lignes as $cle => $l) {
            foreach ($colonnes as $date => $c) {
                $valeur = $valeurs[$l][$c] ?? '';
                $cellules[$cle][$date] = \is_string($valeur) ? $valeur : (string) $valeur;
            }
        }

        $programmes = [];
        foreach ($lignesCulte as $l) {
            foreach ($colonnes as $date => $c) {
                $valeur = $valeurs[$l][$c] ?? null;
                if (!\is_string($valeur)) {
                    continue;
                }
                foreach (self::PROGRAMS as $programme => $motif) {
                    if (preg_match($motif, Text::label($valeur)) && !\in_array($programme, $programmes[$date] ?? [], true)) {
                        $programmes[$date][] = $programme;
                    }
                }
            }
        }
        ksort($programmes);

        return new ReadGrid($colonnes, $lignes, $cellules, $programmes);
    }

    /** @param array<string, int> $colonnes */
    private function hasDates(array $ligne, array $colonnes): bool
    {
        $dates = 0;
        foreach ($colonnes as $c) {
            $valeur = $ligne[$c] ?? null;
            $dates += (\is_int($valeur) || \is_float($valeur)) && $valeur >= 36526 && $valeur <= 73051 ? 1 : 0;
        }

        return $dates >= 2;
    }

    /**
     * La première ligne qui contient des dates : celle des samedis.
     *
     * @return array{int, array<string, int>} indice de ligne, date => indice de colonne
     */
    public function findDates(array $valeurs): array
    {
        foreach ($valeurs as $l => $ligne) {
            $dates = [];
            foreach ($ligne as $c => $valeur) {
                // Entre 2000 et 2100 : une date sous forme de numéro de série.
                if ((\is_int($valeur) || \is_float($valeur)) && $valeur >= 36526 && $valeur <= 73051) {
                    $dates[self::dateFromSerial($valeur)] = $c;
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

    public static function dateFromSerial(int|float $serie): string
    {
        return (new \DateTimeImmutable('1899-12-30'))->modify(sprintf('+%d days', (int) $serie))->format('Y-m-d');
    }
}
