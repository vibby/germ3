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
    public function createLink(\App\Entity\Person $personne, QuarterPeriod $periode): string
    {
        $jeton = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->em->persist(new \App\Entity\AvailabilityLink(
            $personne,
            $periode->code(),
            self::fingerprint($jeton),
            $this->clock->now(),
            $periode->next()->start(),
        ));
        $this->em->flush();

        return $jeton;
    }

    public function find(string $jeton): ?\App\Entity\AvailabilityLink
    {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $jeton)) {
            return null;
        }
        $lien = $this->links->findOneBy(['fingerprint' => self::fingerprint($jeton)]);

        return null !== $lien && $lien->isValid($this->clock->now()) ? $lien : null;
    }

    /** Révoque tous les liens de la personne pour ce trimestre. @return int nombre de liens révoqués */
    public function revoke(\App\Entity\Person $personne, QuarterPeriod $periode): int
    {
        $n = 0;
        foreach ($this->links->findBy(['person' => $personne, 'period' => $periode->code()]) as $lien) {
            if ($lien->isValid($this->clock->now())) {
                $lien->revoke($this->clock->now());
                ++$n;
            }
        }
        $this->em->flush();

        return $n;
    }

    public function response(\App\Entity\Person $personne, QuarterPeriod $periode): ?\App\Entity\AvailabilityResponse
    {
        return $this->responses->findOneBy(['person' => $personne, 'period' => $periode->code()]);
    }

    /**
     * @param list<string> $disponible samedis disponibles
     * @param list<string> $incertain  samedis « je ne sais pas encore » ; les autres samedis du trimestre sont indisponibles
     */
    public function answer(\App\Entity\Person $personne, QuarterPeriod $periode, array $disponible, array $incertain = []): \App\Entity\AvailabilityResponse
    {
        $reponse = $this->response($personne, $periode);
        if (null === $reponse) {
            $reponse = new \App\Entity\AvailabilityResponse($personne, $periode->code());
            $this->em->persist($reponse);
        }
        $incertain = array_values(array_intersect($periode->saturdays(), array_diff($incertain, $disponible)));
        $reponse->answer(array_values(array_diff($periode->saturdays(), $disponible, $incertain)), $this->clock->now(), $incertain);
        $this->em->flush();

        return $reponse;
    }

    public function isAvailable(\App\Entity\Person $personne, string $samedi): bool
    {
        return $this->response($personne, QuarterPeriod::containing($samedi))?->isAvailable($samedi) ?? true;
    }

    /** @return array<int, \App\Entity\AvailabilityResponse> id de la personne => réponse */
    public function responsesFor(QuarterPeriod $periode): array
    {
        $parPersonne = [];
        foreach ($this->responses->findBy(['period' => $periode->code()]) as $reponse) {
            $parPersonne[$reponse->getPerson()->getId()] = $reponse;
        }

        return $parPersonne;
    }

    /** Efface liens et réponses des trimestres finis depuis plus d'un an. @return int lignes effacées */
    public function deleteOld(): int
    {
        $limite = QuarterPeriod::containing($this->clock->now()->modify('-1 year')->format('Y-m-d'))->code();
        $n = 0;
        foreach ([\App\Entity\AvailabilityLink::class, \App\Entity\AvailabilityResponse::class] as $classe) {
            $n += $this->em->createQueryBuilder()->delete($classe, 'x')
                ->where('x.period < :limite')->setParameter('limite', $limite)
                ->getQuery()->execute();
        }

        return $n;
    }

    private static function fingerprint(string $jeton): string
    {
        return hash('sha256', $jeton);
    }
}
