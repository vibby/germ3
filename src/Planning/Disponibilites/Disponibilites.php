<?php

namespace App\Planning\Disponibilites;

use App\Entity\LienDisponibilites;
use App\Entity\Personne;
use App\Entity\ReponseDisponibilites;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Repository\LienDisponibilitesRepository;
use App\Repository\ReponseDisponibilitesRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Les disponibilités que chacun donne pour un trimestre, par un lien
 * personnel. Sans réponse, une personne est disponible tous les samedis.
 */
final class Disponibilites
{
    public function __construct(
        private readonly LienDisponibilitesRepository $liens,
        private readonly ReponseDisponibilitesRepository $reponses,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
    ) {
    }

    /**
     * Crée un lien personnel, valable jusqu'à la fin du trimestre.
     *
     * @return string le jeton, à mettre dans l'adresse ; il n'est gardé nulle part
     */
    public function creerLien(Personne $personne, PeriodeTrimestre $periode): string
    {
        $jeton = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->em->persist(new LienDisponibilites(
            $personne,
            $periode->code(),
            self::empreinte($jeton),
            $this->horloge->now(),
            $periode->suivant()->debut(),
        ));
        $this->em->flush();

        return $jeton;
    }

    public function trouver(string $jeton): ?LienDisponibilites
    {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $jeton)) {
            return null;
        }
        $lien = $this->liens->findOneBy(['empreinte' => self::empreinte($jeton)]);

        return null !== $lien && $lien->estValable($this->horloge->now()) ? $lien : null;
    }

    /** Révoque tous les liens de la personne pour ce trimestre. @return int nombre de liens révoqués */
    public function revoquer(Personne $personne, PeriodeTrimestre $periode): int
    {
        $n = 0;
        foreach ($this->liens->findBy(['personne' => $personne, 'periode' => $periode->code()]) as $lien) {
            if ($lien->estValable($this->horloge->now())) {
                $lien->revoquer($this->horloge->now());
                ++$n;
            }
        }
        $this->em->flush();

        return $n;
    }

    public function reponse(Personne $personne, PeriodeTrimestre $periode): ?ReponseDisponibilites
    {
        return $this->reponses->findOneBy(['personne' => $personne, 'periode' => $periode->code()]);
    }

    /**
     * @param list<string> $disponible samedis disponibles
     * @param list<string> $incertain  samedis « je ne sais pas encore » ; les autres samedis du trimestre sont indisponibles
     */
    public function repondre(Personne $personne, PeriodeTrimestre $periode, array $disponible, array $incertain = []): ReponseDisponibilites
    {
        $reponse = $this->reponse($personne, $periode);
        if (null === $reponse) {
            $reponse = new ReponseDisponibilites($personne, $periode->code());
            $this->em->persist($reponse);
        }
        $incertain = array_values(array_intersect($periode->samedis(), array_diff($incertain, $disponible)));
        $reponse->repondre(array_values(array_diff($periode->samedis(), $disponible, $incertain)), $this->horloge->now(), $incertain);
        $this->em->flush();

        return $reponse;
    }

    public function estDisponible(Personne $personne, string $samedi): bool
    {
        return $this->reponse($personne, PeriodeTrimestre::contenant($samedi))?->estDisponible($samedi) ?? true;
    }

    /** @return array<int, ReponseDisponibilites> id de la personne => réponse */
    public function reponsesDu(PeriodeTrimestre $periode): array
    {
        $parPersonne = [];
        foreach ($this->reponses->findBy(['periode' => $periode->code()]) as $reponse) {
            $parPersonne[$reponse->getPersonne()->getId()] = $reponse;
        }

        return $parPersonne;
    }

    /** Efface liens et réponses des trimestres finis depuis plus d'un an. @return int lignes effacées */
    public function effacerLesAnciennes(): int
    {
        $limite = PeriodeTrimestre::contenant($this->horloge->now()->modify('-1 year')->format('Y-m-d'))->code();
        $n = 0;
        foreach ([LienDisponibilites::class, ReponseDisponibilites::class] as $classe) {
            $n += $this->em->createQueryBuilder()->delete($classe, 'x')
                ->where('x.periode < :limite')->setParameter('limite', $limite)
                ->getQuery()->execute();
        }

        return $n;
    }

    private static function empreinte(string $jeton): string
    {
        return hash('sha256', $jeton);
    }
}
