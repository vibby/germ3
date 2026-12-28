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

    /** @return list<array{nom: string, places: list<string>, postes: list<string>, proche: ?Personne}> */
    public function du(Trimestre $trimestre): array
    {
        $inconnus = [];
        foreach ($this->affectations->findBy(['trimestre' => $trimestre, 'personne' => null], ['date' => 'ASC']) as $a) {
            $cle = Texte::cle($a->getNomDansLeSheet());
            $inconnus[$cle] ??= ['nom' => $a->getNomDansLeSheet(), 'places' => [], 'postes' => [], 'proche' => $this->personnes->laPlusProche($cle)];
            if (!\in_array($a->getPoste()->getLibelle(), $inconnus[$cle]['postes'], true)) {
                $inconnus[$cle]['postes'][] = $a->getPoste()->getLibelle();
            }
            $inconnus[$cle]['places'][] = sprintf('%s, %s', Synchroniseur::dateLisible($a->getDate()->format('Y-m-d')), mb_strtolower($a->getPoste()->getLibelle()));
        }

        return array_values($inconnus);
    }

    /** Crée la personne, avec les postes qu'elle tient déjà dans le planning. */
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
     * Le nom devient une autre orthographe de la personne. Elle reçoit les postes
     * tenus sous ce nom, ou garde ces places sans les postes.
     */
    public function associer(string $nom, Personne $personne, bool $avecPostes): void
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
        $this->placer($personne, $places, $avecPostes);
    }

    /**
     * Ce texte du Sheet n'est pas une personne (horaire, note…) : ses places
     * sortent du planning de germ. Elles reviennent si la case change dans le Sheet.
     *
     * @return int le nombre de places écartées
     */
    public function ecarter(string $nom): int
    {
        $places = $this->places($nom);
        foreach ($places as $affectation) {
            $this->em->remove($affectation);
        }
        $this->em->flush();

        return \count($places);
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
    private function placer(Personne $personne, array $places, bool $avecPostes = true): void
    {
        foreach ($places as $affectation) {
            $affectation->reconnaitre($personne);
            if ($avecPostes) {
                $personne->ajouterPoste($affectation->getPoste());
            } elseif (!$personne->aLePoste($affectation->getPoste())) {
                $affectation->accepterSansPoste();
            }
        }
        $this->em->flush();
    }
}
