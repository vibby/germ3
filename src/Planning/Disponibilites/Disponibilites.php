<?php

namespace App\Planning\Disponibilites;

use App\Entity\AvailabilityLink;
use App\Entity\Person;
use App\Entity\AvailabilityResponse;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Repository\AvailabilityLinkRepository;
use App\Repository\AvailabilityResponseRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Les disponibilités que chacun donne pour un trimestre, par un lien
 * personnel. Sans réponse, une personne est disponible tous les samedis.
 */
final class Disponibilites
{
    public function __construct(
        private readonly \App\Repository\AvailabilityLinkRepository $liens,
        private readonly \App\Repository\AvailabilityResponseRepository $reponses,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
    ) {
    }

    /**
     * Crée un lien personnel, valable jusqu'à la fin du trimestre.
     *
     * @return string le jeton, à mettre dans l'adresse ; il n'est gardé nulle part
     */
    public function creerLien(\App\Entity\Person $personne, PeriodeTrimestre $periode): string
    {
        $jeton = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->em->persist(new \App\Entity\AvailabilityLink(
            $personne,
            $periode->code(),
            self::empreinte($jeton),
            $this->horloge->now(),
            $periode->suivant()->debut(),
        ));
        $this->em->flush();

        return $jeton;
    }

    public function trouver(string $jeton): ?\App\Entity\AvailabilityLink
    {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $jeton)) {
            return null;
        }
        $lien = $this->liens->findOneBy(['fingerprint' => self::empreinte($jeton)]);

        return null !== $lien && $lien->isValid($this->horloge->now()) ? $lien : null;
    }

    /** Révoque tous les liens de la personne pour ce trimestre. @return int nombre de liens révoqués */
    public function revoquer(\App\Entity\Person $personne, PeriodeTrimestre $periode): int
    {
        $n = 0;
        foreach ($this->liens->findBy(['person' => $personne, 'period' => $periode->code()]) as $lien) {
            if ($lien->isValid($this->horloge->now())) {
                $lien->revoke($this->horloge->now());
                ++$n;
            }
        }
        $this->em->flush();

        return $n;
    }

    public function reponse(\App\Entity\Person $personne, PeriodeTrimestre $periode): ?\App\Entity\AvailabilityResponse
    {
        return $this->reponses->findOneBy(['person' => $personne, 'period' => $periode->code()]);
    }

    /**
     * @param list<string> $disponible samedis disponibles
     * @param list<string> $incertain  samedis « je ne sais pas encore » ; les autres samedis du trimestre sont indisponibles
     */
    public function repondre(\App\Entity\Person $personne, PeriodeTrimestre $periode, array $disponible, array $incertain = []): \App\Entity\AvailabilityResponse
    {
        $reponse = $this->reponse($personne, $periode);
        if (null === $reponse) {
            $reponse = new \App\Entity\AvailabilityResponse($personne, $periode->code());
            $this->em->persist($reponse);
        }
        $incertain = array_values(array_intersect($periode->samedis(), array_diff($incertain, $disponible)));
        $reponse->answer(array_values(array_diff($periode->samedis(), $disponible, $incertain)), $this->horloge->now(), $incertain);
        $this->em->flush();

        return $reponse;
    }

    public function estDisponible(\App\Entity\Person $personne, string $samedi): bool
    {
        return $this->reponse($personne, PeriodeTrimestre::contenant($samedi))?->isAvailable($samedi) ?? true;
    }

    /** @return array<int, \App\Entity\AvailabilityResponse> id de la personne => réponse */
    public function reponsesDu(PeriodeTrimestre $periode): array
    {
        $parPersonne = [];
        foreach ($this->reponses->findBy(['period' => $periode->code()]) as $reponse) {
            $parPersonne[$reponse->getPerson()->getId()] = $reponse;
        }

        return $parPersonne;
    }

    /** Efface liens et réponses des trimestres finis depuis plus d'un an. @return int lignes effacées */
    public function effacerLesAnciennes(): int
    {
        $limite = PeriodeTrimestre::contenant($this->horloge->now()->modify('-1 year')->format('Y-m-d'))->code();
        $n = 0;
        foreach ([\App\Entity\AvailabilityLink::class, \App\Entity\AvailabilityResponse::class] as $classe) {
            $n += $this->em->createQueryBuilder()->delete($classe, 'x')
                ->where('x.period < :limite')->setParameter('limite', $limite)
                ->getQuery()->execute();
        }

        return $n;
    }

    private static function empreinte(string $jeton): string
    {
        return hash('sha256', $jeton);
    }
}
