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
    public function freeSlots(\App\Entity\Quarter $quarter, \DateTimeImmutable $today): array
    {
        $taken = [];
        foreach ($this->assignments->findBy(['quarter' => $quarter]) as $a) {
            $key = $a->getDate()->format('Y-m-d').'/'.$a->getDuty()->getId();
            $taken[$key] = ($taken[$key] ?? 0) + 1;
        }
        $free = [];
        foreach ($quarter->getSaturdays() as $saturday) {
            if (\in_array('retraite', $quarter->getPrograms()[$saturday] ?? [], true)) {
                continue;
            }
            foreach ($this->duties->inOrder() as $duty) {
                $date = $duty->dateForSaturday($saturday);
                if ($date < $today->format('Y-m-d')) {
                    continue;
                }
                $rest = $duty->getPlaces() - ($taken[$date.'/'.$duty->getId()] ?? 0);
                if ($rest > 0) {
                    $free[$date][$duty->getId()] = $rest;
                }
            }
        }
        ksort($free);

        return $free;
    }

    /** @return array<string, array<int, list<?\App\Entity\Person>>> date => poste => une personne par place libre, null si personne ne convient */
    public function propose(\App\Entity\Quarter $quarter, \DateTimeImmutable $today): array
    {
        $free = $this->freeSlots($quarter, $today);
        if ([] === $free) {
            return [];
        }
        $people = $this->people->findBy([], ['name' => 'ASC']);
        $duties = [];
        foreach ($this->duties->inOrder() as $duty) {
            $duties[$duty->getId()] = $duty;
        }
        $start = $quarter->getSaturdays()[0];
        $services = $this->services($quarter, $start);
        $replies = [];
        foreach ($quarter->getSaturdays() as $saturday) {
            $period = QuarterPeriod::containing($saturday);
            $replies[$period->code()] ??= $this->availabilities->responsesFor($period);
        }

        $proposal = [];
        foreach ($free as $date => $byDuty) {
            $slots = [];
            foreach ($byDuty as $dutyId => $count) {
                array_push($slots, ...array_fill(0, $count, $dutyId));
            }
            $costs = [];
            foreach ($slots as $dutyId) {
                // Les disponibilités sont demandées par samedi : elles valent pour sa semaine.
                $saturday = $duties[$dutyId]->saturdayOf($date);
                $unavailable = $replies[QuarterPeriod::containing($saturday)->code()] ?? [];
                $costs[] = array_map(function (\App\Entity\Person $p) use ($unavailable, $date, $saturday, $duties, $dutyId, $start, $services) {
                    $response = $unavailable[$p->getId()] ?? null;
                    if (false === $response?->isAvailable($saturday)) {
                        return null;
                    }
                    $cost = $this->cost($p, $duties[$dutyId], $date, $start, $services[$p->getId()] ?? []);

                    return null === $cost ? null : $cost + ($response?->isUncertain($saturday) ? self::UNCERTAIN : 0);
                }, $people);
            }
            foreach (Allocation::cheapest($costs) as $i => $column) {
                $person = null === $column ? null : $people[$column];
                $proposal[$date][$slots[$i]][] = $person;
                if (null !== $person) {
                    $services[$person->getId()][] = [$date, $slots[$i]];
                }
            }
        }

        return $proposal;
    }

    /** @return array<int, list<array{string, int}>> personne => [date, poste] de ses services */
    private function services(\App\Entity\Quarter $quarter, string $start): array
    {
        $since = (new \DateTimeImmutable($start))->modify(sprintf('-%d days', self::DAYS_BEFORE))->format('Y-m-d');
        $services = [];
        /** @var Assignment $a */
        foreach ($this->assignments->findAll() as $a) {
            $date = $a->getDate()->format('Y-m-d');
            if (null !== $a->getPerson() && ($a->getQuarter() === $quarter || ($date >= $since && $date < $start))) {
                $services[$a->getPerson()->getId()][] = [$date, $a->getDuty()->getId()];
            }
        }

        return $services;
    }

    /** @param list<array{string, int}> $services */
    private function cost(\App\Entity\Person $person, \App\Entity\Duty $duty, string $date, string $start, array $services): ?float
    {
        if (!$person->canHold($duty)) {
            return null;
        }
        $cost = 0.0;
        $day = new \DateTimeImmutable($date);
        foreach ($services as [$other, $dutyId]) {
            $gap = $day->diff(new \DateTimeImmutable($other))->days;
            if (0 === $gap) {
                return null;
            }
            foreach (self::TOO_CLOSE as $days => $penalty) {
                if ($gap <= $days) {
                    $cost += $penalty;
                    break;
                }
            }
            $cost += $other < $start ? self::PER_SERVICE_BEFORE : self::PER_SERVICE;
            if ($dutyId === $duty->getId()) {
                $cost += self::PER_SERVICE_SAME_ROLE;
            }
        }

        return $cost;
    }
}
