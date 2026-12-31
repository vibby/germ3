<?php

namespace App\Planning\Grille;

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
final class LecteurGrille
{
    /**
     * Ligne qui ferme la partie « culte du samedi matin », même sans événement
     * pour la section qui suit : les programmes (sainte cène…) sont lus au-dessus.
     */
    private const FIN_CULTE = '/^(SABBAT APRES-MIDI|EN SEMAINE)/';

    private const PROGRAMMES = [
        'sainte_cene' => '/COMMUNION|SAINTE CENE/',
        'retraite' => '/RETRAITE/',
    ];

    /**
     * @param list<list<mixed>> $valeurs lignes du Sheet, telles que les renvoie l'API
     *                                   (valueRenderOption=UNFORMATTED_VALUE, dates en numéros de série)
     * @param list<\App\Entity\Duty>        $postes   postes dont on lit la ligne
     */
    public function lire(array $valeurs, array $postes): GrilleLue
    {
        [$ligneDates, $colonnes] = $this->trouverLesDates($valeurs);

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
            $norme = Texte::libelle($libelle);
            $ouvre = array_values(array_filter($evenements, fn (\App\Entity\Event $e) => $e->opensItsSection($norme)));
            if ([] !== $ouvre) {
                $section = $ouvre[0];
            } elseif (null === $section && 1 === preg_match(self::FIN_CULTE, $norme)) {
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
                    $lignes[$poste->getKey()] ??= $this->porteDesDates($valeurs[$l], $colonnes) ? $l + 1 : $l;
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
                foreach (self::PROGRAMMES as $programme => $motif) {
                    if (preg_match($motif, Texte::libelle($valeur)) && !\in_array($programme, $programmes[$date] ?? [], true)) {
                        $programmes[$date][] = $programme;
                    }
                }
            }
        }
        ksort($programmes);

        return new GrilleLue($colonnes, $lignes, $cellules, $programmes);
    }

    /** @param array<string, int> $colonnes */
    private function porteDesDates(array $ligne, array $colonnes): bool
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
    public function trouverLesDates(array $valeurs): array
    {
        foreach ($valeurs as $l => $ligne) {
            $dates = [];
            foreach ($ligne as $c => $valeur) {
                // Entre 2000 et 2100 : une date sous forme de numéro de série.
                if ((\is_int($valeur) || \is_float($valeur)) && $valeur >= 36526 && $valeur <= 73051) {
                    $dates[self::dateDepuisSerie($valeur)] = $c;
                }
            }
            if (\count($dates) >= 2) {
                return [$l, $dates];
            }
        }

        throw new \RuntimeException('No row of dates found in the Sheet.');
    }

    public static function serieDepuisDate(string $date): int
    {
        return (int) (new \DateTimeImmutable('1899-12-30'))->diff(new \DateTimeImmutable($date))->days;
    }

    public static function dateDepuisSerie(int|float $serie): string
    {
        return (new \DateTimeImmutable('1899-12-30'))->modify(sprintf('+%d days', (int) $serie))->format('Y-m-d');
    }
}
