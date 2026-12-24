<?php

namespace App\Planning\Synchronisation;

use App\Entity\Affectation;
use App\Entity\Personne;
use App\Entity\Trimestre;
use App\Planning\Grille\Texte;
use App\Repository\AffectationRepository;
use App\Repository\PersonneRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Les noms lus dans le Sheet qui ne correspondent à personne de connu, et leur résolution. */
final class NomsInconnus
{
    public function __construct(
        private readonly AffectationRepository $affectations,
        private readonly PersonneRepository $personnes,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return list<array{nom: string, places: list<string>, roles: list<string>, proche: ?Personne}> */
    public function du(Trimestre $trimestre): array
    {
        $inconnus = [];
        foreach ($this->affectations->findBy(['trimestre' => $trimestre, 'personne' => null], ['date' => 'ASC']) as $a) {
            $cle = Texte::cle($a->getNomDansLeSheet());
            $inconnus[$cle] ??= ['nom' => $a->getNomDansLeSheet(), 'places' => [], 'roles' => [], 'proche' => $this->personnes->laPlusProche($cle)];
            if (!\in_array($a->getRole()->getLibelle(), $inconnus[$cle]['roles'], true)) {
                $inconnus[$cle]['roles'][] = $a->getRole()->getLibelle();
            }
            $inconnus[$cle]['places'][] = sprintf('%s, %s', Synchroniseur::dateLisible($a->getDate()->format('Y-m-d')), mb_strtolower($a->getRole()->getLibelle()));
        }

        return array_values($inconnus);
    }

    /** Crée la personne, avec les rôles qu'elle tient déjà dans le planning. */
    public function creer(string $nom): Personne
    {
        $places = $this->places($nom);
        foreach ($this->personnes->findAll() as $personne) {
            if ($personne->repondA($nom)) {
                throw new \DomainException(sprintf('« %s » désigne déjà %s.', $nom, $personne->getNom()));
            }
        }
        $personne = new Personne($nom);
        $this->em->persist($personne);
        $this->placer($personne, $places);

        return $personne;
    }

    /**
     * Le nom devient une autre orthographe de la personne. Elle reçoit les rôles
     * tenus sous ce nom, ou garde ces places sans les rôles.
     */
    public function associer(string $nom, Personne $personne, bool $avecRoles): void
    {
        $places = $this->places($nom);
        foreach ($this->personnes->findAll() as $autre) {
            if ($autre !== $personne && $autre->repondA($nom)) {
                throw new \DomainException(sprintf('« %s » désigne déjà %s.', $nom, $autre->getNom()));
            }
        }
        if (!$personne->repondA($nom)) {
            $personne->ajouterAlias($nom);
        }
        $this->placer($personne, $places, $avecRoles);
    }

    /** @return non-empty-list<Affectation> dans tous les trimestres */
    private function places(string $nom): array
    {
        $cle = Texte::cle($nom);
        $places = array_values(array_filter(
            $this->affectations->findBy(['personne' => null]),
            fn (Affectation $a) => Texte::cle($a->getNomDansLeSheet()) === $cle,
        ));

        return $places ?: throw new \DomainException(sprintf('« %s » n’est plus un nom inconnu du planning.', $nom));
    }

    /** @param list<Affectation> $places */
    private function placer(Personne $personne, array $places, bool $avecRoles = true): void
    {
        foreach ($places as $affectation) {
            $affectation->reconnaitre($personne);
            if ($avecRoles) {
                $personne->ajouterRole($affectation->getRole());
            } elseif (!$personne->aLeRole($affectation->getRole())) {
                $affectation->accepterSansRole();
            }
        }
        $this->em->flush();
    }
}
