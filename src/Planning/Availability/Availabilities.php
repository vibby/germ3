<?php

namespace App\Planning\Availability;

use App\Entity\AvailabilityLink;
use App\Entity\Person;
use App\Entity\AvailabilityResponse;
use App\Planning\Quarter\QuarterPeriod;
use App\Repository\AvailabilityLinkRepository;
use App\Repository\AvailabilityResponseRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Les disponibilités que chacun donne pour un trimestre, par un lien
 * personnel. Sans réponse, une personne est disponible tous les samedis.
 */
final class Availabilities
{
    public function __construct(
        private readonly \App\Repository\AvailabilityLinkRepository $links,
        private readonly \App\Repository\AvailabilityResponseRepository $responses,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Crée un lien personnel, valable jusqu'à la fin du trimestre.
     *
     * @return string le jeton, à mettre dans l'adresse ; il n'est gardé nulle part
     */
    public function createLink(\App\Entity\Person $person, QuarterPeriod $period): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->em->persist(new \App\Entity\AvailabilityLink(
            $person,
            $period->code(),
            self::fingerprint($token),
            $this->clock->now(),
            $period->next()->start(),
        ));
        $this->em->flush();

        return $token;
    }

    public function find(string $token): ?\App\Entity\AvailabilityLink
    {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            return null;
        }
        $link = $this->links->findOneBy(['fingerprint' => self::fingerprint($token)]);

        return null !== $link && $link->isValid($this->clock->now()) ? $link : null;
    }

    /** Révoque tous les liens de la personne pour ce trimestre. @return int nombre de liens révoqués */
    public function revoke(\App\Entity\Person $person, QuarterPeriod $period): int
    {
        $n = 0;
        foreach ($this->links->findBy(['person' => $person, 'period' => $period->code()]) as $link) {
            if ($link->isValid($this->clock->now())) {
                $link->revoke($this->clock->now());
                ++$n;
            }
        }
        $this->em->flush();

        return $n;
    }

    public function response(\App\Entity\Person $person, QuarterPeriod $period): ?\App\Entity\AvailabilityResponse
    {
        return $this->responses->findOneBy(['person' => $person, 'period' => $period->code()]);
    }

    /**
     * @param list<string> $available samedis disponibles
     * @param list<string> $uncertain  samedis « je ne sais pas encore » ; les autres samedis du trimestre sont indisponibles
     */
    public function answer(\App\Entity\Person $person, QuarterPeriod $period, array $available, array $uncertain = []): \App\Entity\AvailabilityResponse
    {
        $response = $this->response($person, $period);
        if (null === $response) {
            $response = new \App\Entity\AvailabilityResponse($person, $period->code());
            $this->em->persist($response);
        }
        $uncertain = array_values(array_intersect($period->saturdays(), array_diff($uncertain, $available)));
        $response->answer(array_values(array_diff($period->saturdays(), $available, $uncertain)), $this->clock->now(), $uncertain);
        $this->em->flush();

        return $response;
    }

    public function isAvailable(\App\Entity\Person $person, string $saturday): bool
    {
        return $this->response($person, QuarterPeriod::containing($saturday))?->isAvailable($saturday) ?? true;
    }

    /** @return array<int, \App\Entity\AvailabilityResponse> id de la personne => réponse */
    public function responsesFor(QuarterPeriod $period): array
    {
        $byPerson = [];
        foreach ($this->responses->findBy(['period' => $period->code()]) as $response) {
            $byPerson[$response->getPerson()->getId()] = $response;
        }

        return $byPerson;
    }

    /** Efface liens et réponses des trimestres finis depuis plus d'un an. @return int lignes effacées */
    public function deleteOld(): int
    {
        $limit = QuarterPeriod::containing($this->clock->now()->modify('-1 year')->format('Y-m-d'))->code();
        $n = 0;
        foreach ([\App\Entity\AvailabilityLink::class, \App\Entity\AvailabilityResponse::class] as $className) {
            $n += $this->em->createQueryBuilder()->delete($className, 'x')
                ->where('x.period < :limite')->setParameter('limite', $limit)
                ->getQuery()->execute();
        }

        return $n;
    }

    private static function fingerprint(string $token): string
    {
        return hash('sha256', $token);
    }
}
