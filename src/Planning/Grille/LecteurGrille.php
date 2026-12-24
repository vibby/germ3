<?php

namespace App\Planning\Grille;

use App\Entity\Role;

/**
 * Lit la grille d'un Sheet trimestriel : un samedi par colonne, un rôle par
 * ligne, libellé du rôle en colonne B.
 *
 * Les lignes sont repérées par leur libellé et les colonnes par leur date,
 * jamais par leur position : un responsable peut insérer une ligne ou une
 * colonne sans rien casser.
 */
final class LecteurGrille
{
    /** Ligne qui ferme la partie « culte du samedi matin ». */
    private const FIN_CULTE = '/^(SABBAT APRES-MIDI|EN SEMAINE)/';

    private const PROGRAMMES = [
        'sainte_cene' => '/COMMUNION|SAINTE CENE/',
        'retraite' => '/RETRAITE/',
    ];

    /**
     * @param list<list<mixed>> $valeurs lignes du Sheet, telles que les renvoie l'API
     *                                   (valueRenderOption=UNFORMATTED_VALUE, dates en numéros de série)
     * @param list<Role>        $roles   rôles dont on lit la ligne
     */
    public function lire(array $valeurs, array $roles): GrilleLue
    {
        [$ligneDates, $colonnes] = $this->trouverLesDates($valeurs);

        $lignes = [];
        $lignesCulte = [];
        for ($l = $ligneDates + 1, $n = \count($valeurs); $l < $n; ++$l) {
            $libelle = $valeurs[$l][1] ?? null;
            if (!\is_string($libelle) || '' === trim($libelle)) {
                continue;
            }
            $norme = Texte::libelle($libelle);
            if (preg_match(self::FIN_CULTE, $norme)) {
                break;
            }
            $lignesCulte[] = $l;
            foreach ($roles as $role) {
                if ($role->correspondA($norme)) {
                    $lignes[$role->getCle()] ??= $l;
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

        throw new \RuntimeException('Aucune ligne de dates trouvée dans le Sheet.');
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
