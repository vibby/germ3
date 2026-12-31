<?php

namespace App\Planning\Filling;

use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Availability\Availabilities;
use App\Planning\Quarter\QuarterPeriod;
use App\Repository\AssignmentRepository;
use App\Repository\PersonRepository;
use App\Repository\DutyRepository;

/**
 * Propose qui mettre aux places libres d'un trimestre. N'écrit rien.
 *
 * Toujours respecté : la personne a le poste, ne tient qu'une place par
 * samedi, et n'est pas mise un samedi où elle a dit ne pas être disponible
 * (sans réponse, elle est disponible). Ensuite, au mieux : éviter les samedis
 * où elle ne sait pas encore, espacer les services et les partager également.
 */
final class Proposal
{
    /** Écart en jours avec un autre service de la personne => pénalité. */
    private const TOO_CLOSE = [7 => 200, 14 => 40, 21 => 10];
    private const PER_SERVICE = 30;
    /** « Je ne sais pas encore » : seulement si personne d'autre ne convient vraiment. */
    private const UNCERTAIN = 1000;
    private const PER_SERVICE_BEFORE = 10;
    private const PER_SERVICE_SAME_ROLE = 5;
    private const DAYS_BEFORE = 91;

    public function __construct(
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly \App\Repository\PersonRepository $people,
        private readonly \App\Repository\DutyRepository $duties,
        private readonly Availabilities $availabilities,
    ) {
    }

    /**
     * Les places libres des événements à venir, sauf les semaines de retraite spirituelle.
     *
     * @return array<string, array<int, int>> date => poste => nombre de places
     */
    public function freeSlots(\App\Entity\Quarter $trimestre, \DateTimeImmutable $aujourdhui): array
    {
        $prises = [];
        foreach ($this->assignments->findBy(['quarter' => $trimestre]) as $a) {
            $cle = $a->getDate()->format('Y-m-d').'/'.$a->getDuty()->getId();
            $prises[$cle] = ($prises[$cle] ?? 0) + 1;
        }
        $libres = [];
        foreach ($trimestre->getSaturdays() as $samedi) {
            if (\in_array('retraite', $trimestre->getPrograms()[$samedi] ?? [], true)) {
                continue;
            }
            foreach ($this->duties->enOrdre() as $poste) {
                $date = $poste->dateForSaturday($samedi);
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

    /** @return array<string, array<int, list<?\App\Entity\Person>>> date => poste => une personne par place libre, null si personne ne convient */
    public function propose(\App\Entity\Quarter $trimestre, \DateTimeImmutable $aujourdhui): array
    {
        $libres = $this->freeSlots($trimestre, $aujourdhui);
        if ([] === $libres) {
            return [];
        }
        $personnes = $this->people->findBy([], ['name' => 'ASC']);
        $postes = [];
        foreach ($this->duties->enOrdre() as $poste) {
            $postes[$poste->getId()] = $poste;
        }
        $debut = $trimestre->getSaturdays()[0];
        $services = $this->services($trimestre, $debut);
        $reponses = [];
        foreach ($trimestre->getSaturdays() as $samedi) {
            $periode = QuarterPeriod::containing($samedi);
            $reponses[$periode->code()] ??= $this->availabilities->responsesFor($periode);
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
                $samedi = $postes[$idPoste]->saturdayOf($date);
                $indisponibles = $reponses[QuarterPeriod::containing($samedi)->code()] ?? [];
                $couts[] = array_map(function (\App\Entity\Person $p) use ($indisponibles, $date, $samedi, $postes, $idPoste, $debut, $services) {
                    $reponse = $indisponibles[$p->getId()] ?? null;
                    if (false === $reponse?->isAvailable($samedi)) {
                        return null;
                    }
                    $cout = $this->cost($p, $postes[$idPoste], $date, $debut, $services[$p->getId()] ?? []);

                    return null === $cout ? null : $cout + ($reponse?->isUncertain($samedi) ? self::UNCERTAIN : 0);
                }, $personnes);
            }
            foreach (Allocation::cheapest($couts) as $i => $colonne) {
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
    private function services(\App\Entity\Quarter $trimestre, string $debut): array
    {
        $depuis = (new \DateTimeImmutable($debut))->modify(sprintf('-%d days', self::DAYS_BEFORE))->format('Y-m-d');
        $services = [];
        /** @var Assignment $a */
        foreach ($this->assignments->findAll() as $a) {
            $date = $a->getDate()->format('Y-m-d');
            if (null !== $a->getPerson() && ($a->getQuarter() === $trimestre || ($date >= $depuis && $date < $debut))) {
                $services[$a->getPerson()->getId()][] = [$date, $a->getDuty()->getId()];
            }
        }

        return $services;
    }

    /** @param list<array{string, int}> $services */
    private function cost(\App\Entity\Person $personne, \App\Entity\Duty $poste, string $date, string $debut, array $services): ?float
    {
        if (!$personne->canHold($poste)) {
            return null;
        }
        $cout = 0.0;
        $jour = new \DateTimeImmutable($date);
        foreach ($services as [$autre, $idPoste]) {
            $ecart = $jour->diff(new \DateTimeImmutable($autre))->days;
            if (0 === $ecart) {
                return null;
            }
            foreach (self::TOO_CLOSE as $jours => $penalite) {
                if ($ecart <= $jours) {
                    $cout += $penalite;
                    break;
                }
            }
            $cout += $autre < $debut ? self::PER_SERVICE_BEFORE : self::PER_SERVICE;
            if ($idPoste === $poste->getId()) {
                $cout += self::PER_SERVICE_SAME_ROLE;
            }
        }

        return $cout;
    }
}
