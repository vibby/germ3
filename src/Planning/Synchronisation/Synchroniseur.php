<?php

namespace App\Planning\Synchronisation;

use App\Entity\Affectation;
use App\Entity\Alerte;
use App\Entity\CelluleSynchronisee;
use App\Entity\Personne;
use App\Entity\Trimestre;
use App\Google\SheetsClient;
use App\Planning\Grille\GrilleLue;
use App\Planning\Grille\LecteurGrille;
use App\Planning\Grille\Texte;
use App\Planning\Role;
use App\Planning\Statut;
use App\Repository\AffectationRepository;
use App\Repository\CelluleSynchroniseeRepository;
use App\Repository\PersonneRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Synchronisation dans les deux sens entre le Sheet d'un trimestre et la base.
 *
 * Le Sheet détient la grille (qui est placé où), la base tout le reste. Pour
 * savoir qui a modifié quoi, la base garde une copie de chaque cellule telle
 * qu'elle était à la dernière synchronisation (CelluleSynchronisee) :
 *
 * - Sheet → base : une cellule différente de sa copie a été modifiée par un
 *   responsable ; ses noms remplacent les affectations de la base.
 * - base → Sheet : l'agent n'écrit une cellule que si elle est encore
 *   identique à sa copie. Sinon la modification du responsable l'emporte.
 */
final class Synchroniseur
{
    public function __construct(
        private readonly SheetsClient $sheets,
        private readonly LecteurGrille $lecteur,
        private readonly EntityManagerInterface $em,
        private readonly CelluleSynchroniseeRepository $cellules,
        private readonly AffectationRepository $affectations,
        private readonly PersonneRepository $personnes,
    ) {
    }

    /** Sheet → base. */
    public function tirer(Trimestre $trimestre): Rapport
    {
        $rapport = new Rapport();
        $rapport->premiereSynchro = null === $trimestre->getDerniereSynchro();
        $grille = $this->lecteur->lire($this->sheets->lire($trimestre->getSpreadsheetId()));

        $trimestre->setSamedis($grille->samedis());
        $trimestre->setProgrammes($grille->programmes);

        foreach (Role::cases() as $role) {
            if (!isset($grille->lignes[$role->value])) {
                $this->alerter($trimestre, $rapport, sprintf('La ligne « %s » est introuvable dans le Sheet.', $role->libelle()));
                continue;
            }
            foreach ($grille->samedis() as $date) {
                ++$rapport->cellulesLues;
                $texte = $grille->texte($role, $date);
                $copie = $this->copie($trimestre, $role, $date);
                if (null !== $copie && $copie->getValeur() === $texte) {
                    continue;
                }
                $this->appliquer($trimestre, $role, $date, $texte, $rapport);
                ($copie ?? $this->nouvelleCopie($trimestre, $role, $date))->setValeur($texte);
            }
        }

        $trimestre->setDerniereSynchro(new \DateTimeImmutable());
        $this->em->flush();

        return $rapport;
    }

    /**
     * base → Sheet : remplace une personne par une autre sur une place.
     *
     * Renvoie false, sans rien écrire, si un responsable a modifié la cellule
     * depuis la dernière synchronisation : sa modification l'emporte, et la
     * base est remise à jour depuis le Sheet.
     */
    public function remplacer(Affectation $affectation, Personne $remplacant, Statut $statut = Statut::Confirme): bool
    {
        $trimestre = $affectation->getTrimestre();
        $role = $affectation->getRole();
        $date = $affectation->getDate()->format('Y-m-d');

        $grille = $this->lecteur->lire($this->sheets->lire($trimestre->getSpreadsheetId()));
        $texte = $grille->texte($role, $date);
        $copie = $this->copie($trimestre, $role, $date);
        $a1 = $grille->a1($role, $date);

        $noms = array_map([Texte::class, 'nom'], Texte::decouper($texte, $role->places()));
        $index = array_search(Texte::nom($affectation->getNomDansLeSheet()), $noms, true);

        if (null === $a1 || null === $copie || $copie->getValeur() !== $texte || false === $index) {
            $this->em->persist(new Alerte($trimestre, sprintf(
                'Le %s, %s : le Sheet a été modifié entre-temps, le remplacement de %s par %s n’a pas été écrit. La modification du Sheet est conservée.',
                self::dateLisible($date), mb_strtolower($role->libelle()), $affectation->getNomDansLeSheet(), $remplacant->getNom(),
            )));
            $this->em->flush();
            $this->tirer($trimestre);

            return false;
        }

        $lignes = Texte::decouper($texte, $role->places());
        $lignes[$index] = $remplacant->getNom();
        $nouveauTexte = Texte::joindre($lignes);

        $this->sheets->ecrire($trimestre->getSpreadsheetId(), $a1, $nouveauTexte);
        $copie->setValeur($nouveauTexte);
        $affectation->placer($remplacant, $remplacant->getNom(), Affectation::PAR_AGENT, $statut);
        $remplacant->ajouterRole($role->value);
        $this->em->flush();

        return true;
    }

    private function appliquer(Trimestre $trimestre, Role $role, string $date, string $texte, Rapport $rapport): void
    {
        $noms = array_values(array_filter(
            array_map([Texte::class, 'nom'], Texte::decouper($texte, $role->places())),
            [Texte::class, 'estUnePersonne'],
        ));
        $existantes = $this->affectations->findBy(
            ['trimestre' => $trimestre, 'role' => $role, 'date' => new \DateTimeImmutable($date)],
            ['position' => 'ASC'],
        );
        $parPosition = [];
        foreach ($existantes as $a) {
            $parPosition[$a->getPosition()] = $a;
        }

        $positions = max(\count($noms), \count($parPosition) ? max(array_keys($parPosition)) + 1 : 0);
        for ($p = 0; $p < $positions; ++$p) {
            $nom = $noms[$p] ?? null;
            $affectation = $parPosition[$p] ?? null;
            $avant = $affectation?->getNomDansLeSheet();
            if (null === $affectation && null === $nom) {
                continue;
            }
            if (null !== $affectation && null !== $nom && Texte::nom($avant) === $nom) {
                continue;
            }
            if (!$rapport->premiereSynchro) {
                $rapport->changements[] = new Changement($date, $role, $avant, $nom);
            }
            if (null === $nom) {
                $this->em->remove($affectation);
                continue;
            }
            if (null === $affectation) {
                $affectation = new Affectation($trimestre, new \DateTimeImmutable($date), $role, $p);
                $this->em->persist($affectation);
            }
            $affectation->placer($this->personne($nom, $role, $trimestre, $date, $rapport), $nom, Affectation::PAR_SHEET);
        }
    }

    /**
     * À la première synchronisation d'un trimestre, les noms inconnus créent
     * les personnes. Ensuite, un nom inconnu est signalé, jamais inventé.
     */
    private function personne(string $nom, Role $role, Trimestre $trimestre, string $date, Rapport $rapport): ?Personne
    {
        $personne = $this->trouverPersonne($nom);
        if (null === $personne && $rapport->premiereSynchro) {
            $personne = new Personne($nom);
            $this->em->persist($personne);
        }
        if (null === $personne) {
            $this->alerter($trimestre, $rapport, sprintf(
                'Le %s, %s : « %s » ne correspond à personne de connu. Vérifiez l’orthographe dans le Sheet, ou ajoutez cette personne.',
                self::dateLisible($date), mb_strtolower($role->libelle()), $nom,
            ));

            return null;
        }
        $personne->ajouterRole($role->value);
        $personne->ajouterAlias($nom);

        return $personne;
    }

    private function trouverPersonne(string $nom): ?Personne
    {
        // Les personnes créées pendant cette synchronisation ne sont pas encore en base.
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entite) {
            if ($entite instanceof Personne && $entite->repondA($nom)) {
                return $entite;
            }
        }
        foreach ($this->personnes->findAll() as $p) {
            if ($p->repondA($nom)) {
                return $p;
            }
        }

        return null;
    }

    private function copie(Trimestre $trimestre, Role $role, string $date): ?CelluleSynchronisee
    {
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entite) {
            if ($entite instanceof CelluleSynchronisee && $entite->correspondA($trimestre, $role, $date)) {
                return $entite;
            }
        }

        return $this->cellules->findOneBy(['trimestre' => $trimestre, 'role' => $role, 'date' => new \DateTimeImmutable($date)]);
    }

    private function nouvelleCopie(Trimestre $trimestre, Role $role, string $date): CelluleSynchronisee
    {
        $copie = new CelluleSynchronisee($trimestre, $role, new \DateTimeImmutable($date));
        $this->em->persist($copie);

        return $copie;
    }

    private function alerter(Trimestre $trimestre, Rapport $rapport, string $message): void
    {
        $rapport->alertes[] = $message;
        $this->em->persist(new Alerte($trimestre, $message));
    }

    public static function dateLisible(string $date): string
    {
        static $mois = ['', 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
        $d = new \DateTimeImmutable($date);

        return sprintf('samedi %d %s', (int) $d->format('j'), $mois[(int) $d->format('n')]);
    }
}
