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
 * The availability everyone gives for a quarter, through a personal link.
 * Without an answer, a person is available every Saturday.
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
     * Creates a personal link, valid until the end of the quarter.
     *
     * @return string the token, to put in the address; it is kept nowhere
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

    /** Revokes all the person's links for this quarter. @return int number of links revoked */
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
     * @param list<string> $available Saturdays available
     * @param list<string> $uncertain "I don't know yet" Saturdays; the quarter's other Saturdays are unavailable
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

    /** @return array<int, \App\Entity\AvailabilityResponse> person id => answer */
    public function responsesFor(QuarterPeriod $period): array
    {
        $byPerson = [];
        foreach ($this->responses->findBy(['period' => $period->code()]) as $response) {
            $byPerson[$response->getPerson()->getId()] = $response;
        }

        return $byPerson;
    }

    /** Deletes links and answers of quarters that ended more than a year ago. @return int rows deleted */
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
