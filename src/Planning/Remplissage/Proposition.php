<?php

namespace App\Planning\Remplissage;

use App\Entity\Affectation;
use App\Entity\Personne;
use App\Entity\Poste;
use App\Entity\Trimestre;
use App\Planning\Disponibilites\Disponibilites;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Repository\AffectationRepository;
use App\Repository\PersonneRepository;
use App\Repository\PosteRepository;

/**
 * Propose qui mettre aux places libres d'un trimestre. N'écrit rien.
 *
 * Toujours respecté : la personne a le poste, ne tient qu'une place par
 * samedi, et n'est pas mise un samedi où elle a dit ne pas être disponible
 * (sans réponse, elle est disponible). Ensuite, au mieux : éviter les samedis
 * où elle ne sait pas encore, espacer les services et les partager également.
 */
final class Proposition
{
    /** Écart en jours avec un autre service de la personne => pénalité. */
    private const TROP_PROCHE = [7 => 200, 14 => 40, 21 => 10];
    private const PAR_SERVICE = 30;
    /** « Je ne sais pas encore » : seulement si personne d'autre ne convient vraiment. */
    private const INCERTAIN = 1000;
    private const PAR_SERVICE_AVANT = 10;
    private const PAR_SERVICE_MEME_ROLE = 5;
    private const JOURS_AVANT = 91;

    public function __construct(
        private readonly AffectationRepository $affectations,
        private readonly PersonneRepository $personnes,
        private readonly PosteRepository $postes,
        private readonly Disponibilites $disponibilites,
    ) {
    }

    /**
     * Les places libres des événements à venir, sauf les semaines de retraite spirituelle.
     *
     * @return array<string, array<int, int>> date => poste => nombre de places
     */
    public function placesLibres(Trimestre $trimestre, \DateTimeImmutable $aujourdhui): array
    {
        $prises = [];
        foreach ($this->affectations->findBy(['trimestre' => $trimestre]) as $a) {
            $cle = $a->getDate()->format('Y-m-d').'/'.$a->getPoste()->getId();
            $prises[$cle] = ($prises[$cle] ?? 0) + 1;
        }
        $libres = [];
        foreach ($trimestre->getSamedis() as $samedi) {
            if (\in_array('retraite', $trimestre->getProgrammes()[$samedi] ?? [], true)) {
                continue;
            }
            foreach ($this->postes->enOrdre() as $poste) {
                $date = $poste->dateDuSamedi($samedi);
                if ($date < $aujourdhui->format('Y-m-d')) {
                    continue;
                }
                $reste = $poste->getPlaces() - ($prises[$date.'/'.$poste->getId()] ?? 0);
                if ($reste > 0) {
                    $libres[$date][$poste->getId()] = $reste;
                }
            }
        }
        ksort($libres);

        return $libres;
    }

    /** @return array<string, array<int, list<?Personne>>> date => poste => une personne par place libre, null si personne ne convient */
    public function proposer(Trimestre $trimestre, \DateTimeImmutable $aujourdhui): array
    {
        $libres = $this->placesLibres($trimestre, $aujourdhui);
        if ([] === $libres) {
            return [];
        }
        $personnes = $this->personnes->findBy([], ['nom' => 'ASC']);
        $postes = [];
        foreach ($this->postes->enOrdre() as $poste) {
            $postes[$poste->getId()] = $poste;
        }
        $debut = $trimestre->getSamedis()[0];
        $services = $this->services($trimestre, $debut);
        $reponses = [];
        foreach ($trimestre->getSamedis() as $samedi) {
            $periode = PeriodeTrimestre::contenant($samedi);
            $reponses[$periode->code()] ??= $this->disponibilites->reponsesDu($periode);
        }

        $proposition = [];
        foreach ($libres as $date => $parPoste) {
            $places = [];
            foreach ($parPoste as $idPoste => $nombre) {
                array_push($places, ...array_fill(0, $nombre, $idPoste));
            }
            $couts = [];
            foreach ($places as $idPoste) {
                // Les disponibilités sont demandées par samedi : elles valent pour sa semaine.
                $samedi = $postes[$idPoste]->samediDe($date);
                $indisponibles = $reponses[PeriodeTrimestre::contenant($samedi)->code()] ?? [];
                $couts[] = array_map(function (Personne $p) use ($indisponibles, $date, $samedi, $postes, $idPoste, $debut, $services) {
                    $reponse = $indisponibles[$p->getId()] ?? null;
                    if (false === $reponse?->estDisponible($samedi)) {
                        return null;
                    }
                    $cout = $this->cout($p, $postes[$idPoste], $date, $debut, $services[$p->getId()] ?? []);

                    return null === $cout ? null : $cout + ($reponse?->estIncertain($samedi) ? self::INCERTAIN : 0);
                }, $personnes);
            }
            foreach (Repartition::auMoindreCout($couts) as $i => $colonne) {
                $personne = null === $colonne ? null : $personnes[$colonne];
                $proposition[$date][$places[$i]][] = $personne;
                if (null !== $personne) {
                    $services[$personne->getId()][] = [$date, $places[$i]];
                }
            }
        }

        return $proposition;
    }

    /** @return array<int, list<array{string, int}>> personne => [date, poste] de ses services */
    private function services(Trimestre $trimestre, string $debut): array
    {
        $depuis = (new \DateTimeImmutable($debut))->modify(sprintf('-%d days', self::JOURS_AVANT))->format('Y-m-d');
        $services = [];
        /** @var Affectation $a */
        foreach ($this->affectations->findAll() as $a) {
            $date = $a->getDate()->format('Y-m-d');
            if (null !== $a->getPersonne() && ($a->getTrimestre() === $trimestre || ($date >= $depuis && $date < $debut))) {
                $services[$a->getPersonne()->getId()][] = [$date, $a->getPoste()->getId()];
            }
        }

        return $services;
    }

    /** @param list<array{string, int}> $services */
    private function cout(Personne $personne, Poste $poste, string $date, string $debut, array $services): ?float
    {
        if (!$personne->peutTenir($poste)) {
            return null;
        }
        $cout = 0.0;
        $jour = new \DateTimeImmutable($date);
        foreach ($services as [$autre, $idPoste]) {
            $ecart = $jour->diff(new \DateTimeImmutable($autre))->days;
            if (0 === $ecart) {
                return null;
            }
            foreach (self::TROP_PROCHE as $jours => $penalite) {
                if ($ecart <= $jours) {
                    $cout += $penalite;
                    break;
                }
            }
            $cout += $autre < $debut ? self::PAR_SERVICE_AVANT : self::PAR_SERVICE;
            if ($idPoste === $poste->getId()) {
                $cout += self::PAR_SERVICE_MEME_ROLE;
            }
        }

        return $cout;
    }
}
