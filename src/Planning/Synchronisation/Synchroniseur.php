<?php

namespace App\Planning\Synchronisation;

use App\Entity\Affectation;
use App\Entity\Alerte;
use App\Entity\CelluleSynchronisee;
use App\Entity\Personne;
use App\Entity\Trimestre;
use App\Google\SheetsClient;
use App\Langue\Impossible;
use App\Planning\Grille\GrilleLue;
use App\Planning\Grille\LecteurGrille;
use App\Planning\Grille\Texte;
use App\Entity\Poste;
use App\Planning\Statut;
use App\Repository\AffectationRepository;
use App\Repository\CelluleSynchroniseeRepository;
use App\Repository\PersonneRepository;
use App\Repository\PosteRepository;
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
        private readonly PosteRepository $postes,
        private readonly \App\Repository\TrimestreRepository $trimestres,
        private readonly NotesConnues $notes,
    ) {
    }

    /** Sheet → base. Rien pour un trimestre délié. */
    public function tirer(Trimestre $trimestre): Rapport
    {
        $rapport = new Rapport();
        if (!$trimestre->estRelie()) {
            return $rapport;
        }
        // Au premier import, et tant que la base ne connaît personne, chaque
        // personne reconnue reçoit le rôle qu'elle tient.
        $rapport->premiereSynchro = null === $trimestre->getDerniereSynchro() || 0 === $this->personnes->count([]);
        $postes = $this->postes->enOrdre();
        $grille = $this->lecteur->lire($this->sheets->lire($trimestre->getSpreadsheetId()), $postes);

        // Deux Sheets sur les mêmes dates feraient deux plannings et des rappels en double.
        foreach ($this->trimestres->findAll() as $autre) {
            $communs = array_intersect($grille->samedis(), $autre->getSamedis());
            if ($autre !== $trimestre && [] !== $communs) {
                throw Impossible::traduisible('ses dates (dont le %date%) sont déjà celles du trimestre « %trimestre% ». Un seul Google Sheet par période.', ['%date%' => self::dateLisible(reset($communs)), '%trimestre%' => $autre->getLibelle()]);
            }
        }
        $trimestre->setSamedis($grille->samedis());
        $trimestre->setProgrammes($grille->programmes);

        foreach ($postes as $poste) {
            if (!isset($grille->lignes[$poste->getCle()])) {
                $this->alerter($trimestre, $rapport, sprintf('La ligne « %s » est introuvable dans le Sheet.', $poste->getLibelle()));
                continue;
            }
            // Un poste ajouté après coup est importé comme un nouveau trimestre.
            $premierImport = $rapport->premiereSynchro || 0 === $this->cellules->count(['trimestre' => $trimestre, 'poste' => $poste]);
            foreach ($grille->samedis() as $date) {
                ++$rapport->cellulesLues;
                $texte = $grille->texte($poste, $date);
                $copie = $this->copie($trimestre, $poste, $date);
                if (null !== $copie && $copie->getValeur() === $texte) {
                    continue;
                }
                // La colonne est celle du samedi ; l'affectation a la date de l'événement.
                $this->appliquer($trimestre, $poste, $poste->dateDuSamedi($date), $this->casesDuPoste($texte, $poste, $postes), $rapport, $premierImport);
                ($copie ?? $this->nouvelleCopie($trimestre, $poste, $date))->setValeur($texte);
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
        $poste = $affectation->getPoste();
        $date = $affectation->getDate()->format('Y-m-d');
        if (!$remplacant->aLePoste($poste)) {
            throw Impossible::traduisible('%nom% n’a pas le rôle « %poste% ».', ['%nom%' => $remplacant->getNom(), '%poste%' => $poste->getLibelle()]);
        }
        if (!$trimestre->estRelie()) {
            $affectation->placer($remplacant, $remplacant->getNom(), Affectation::PAR_AGENT, $statut);
            $this->em->flush();

            return true;
        }

        $postes = $this->postes->enOrdre();
        $grille = $this->lecteur->lire($this->sheets->lire($trimestre->getSpreadsheetId()), $postes);
        $samedi = $poste->samediDe($date);
        $texte = $grille->texte($poste, $samedi);
        $copie = $this->copie($trimestre, $poste, $samedi);
        $a1 = $grille->a1($poste, $samedi);

        $noms = array_map(fn (?string $n) => Texte::nom($n ?? ''), self::nomsDuPoste($texte, $poste, $postes));
        $index = array_search(Texte::nom($affectation->getNomDansLeSheet()), $noms, true);

        if (null === $a1 || null === $copie || $copie->getValeur() !== $texte || false === $index) {
            $this->em->persist(new Alerte($trimestre, sprintf(
                'Le %s, %s : le Sheet a été modifié entre-temps, le remplacement de %s par %s n’a pas été écrit. La modification du Sheet est conservée.',
                self::dateLisible($date), mb_strtolower($poste->getLibelle()), $affectation->getNomDansLeSheet(), $remplacant->getNom(),
            ), $poste));
            $this->em->flush();
            $this->tirer($trimestre);

            return false;
        }

        $groupe = self::groupe($poste, $postes);
        $lignes = Texte::parPlace($texte, array_sum(array_map(fn (Poste $r) => $r->getPlaces(), $groupe)));
        $lignes[$index] = $remplacant->getNom();
        $nouveauTexte = Texte::joindre($lignes);

        $this->sheets->ecrire($trimestre->getSpreadsheetId(), $a1, $nouveauTexte);
        foreach ($groupe as $r) {
            $this->copie($trimestre, $r, $samedi)?->setValeur($nouveauTexte);
        }
        $affectation->placer($remplacant, $remplacant->getNom(), Affectation::PAR_AGENT, $statut);
        $this->em->flush();

        return true;
    }

    /**
     * base → Sheet : ajoute des personnes aux places libres, en une seule écriture.
     *
     * Relit d'abord le Sheet. Un nom déjà écrit n'est jamais remplacé : une
     * personne pour qui il ne reste plus de place est laissée de côté.
     *
     * @param array<string, array<int, list<Personne>>> $choix date => identifiant de poste => personnes
     *
     * @return array{ecrites: int, ignorees: int}
     */
    public function remplir(Trimestre $trimestre, array $choix): array
    {
        if (!$trimestre->estRelie()) {
            return $this->remplirDansLaBase($trimestre, $choix);
        }
        $this->tirer($trimestre);
        $postes = $this->postes->enOrdre();
        $grille = $this->lecteur->lire($this->sheets->lire($trimestre->getSpreadsheetId()), $postes);
        $cellules = $copies = $nouvelles = [];
        $ignorees = 0;
        foreach ($choix as $date => $parPoste) {
            foreach ($postes as $poste) {
                $groupe = self::groupe($poste, $postes);
                $demandes = array_sum(array_map(fn (Poste $r) => \count($parPoste[$r->getId()] ?? []), $groupe));
                // Une case partagée est traitée une fois, avec son premier poste.
                if ($groupe[0] !== $poste || 0 === $demandes) {
                    continue;
                }
                $samedi = $poste->samediDe($date);
                $a1 = $grille->a1($poste, $samedi);
                $texte = $grille->texte($poste, $samedi);
                if (null === $a1 || $this->copie($trimestre, $poste, $samedi)?->getValeur() !== $texte) {
                    $ignorees += $demandes;
                    continue;
                }
                $case = [];
                $ajouts = [];
                foreach ($groupe as $r) {
                    $noms = array_values(array_filter(self::nomsDuPoste($texte, $r, $postes), static fn (?string $n) => null !== $n));
                    foreach ($parPoste[$r->getId()] ?? [] as $personne) {
                        if (\count($noms) >= $r->getPlaces() || \in_array($personne->getNom(), array_map([Texte::class, 'nom'], $noms), true)) {
                            ++$ignorees;
                            continue;
                        }
                        $ajouts[] = [$r, $date, \count(array_filter($noms, [Texte::class, 'estUnePersonne'])), $personne];
                        $noms[] = $personne->getNom();
                    }
                    array_push($case, ...array_pad($noms, $r->getPlaces(), null));
                }
                if ([] === $ajouts) {
                    continue;
                }
                $cellules[$a1] = self::texteDeLaCase($case);
                array_push($nouvelles, ...$ajouts);
                foreach ($groupe as $r) {
                    $copies[] = [$this->copie($trimestre, $r, $samedi), $cellules[$a1]];
                }
            }
        }
        if ([] === $cellules) {
            return ['ecrites' => 0, 'ignorees' => $ignorees];
        }

        $this->sheets->ecrirePlusieurs($trimestre->getSpreadsheetId(), $cellules);
        foreach ($copies as [$copie, $valeur]) {
            $copie?->setValeur($valeur);
        }
        foreach ($nouvelles as [$poste, $date, $position, $personne]) {
            $affectation = new Affectation($trimestre, new \DateTimeImmutable($date), $poste, $position);
            $affectation->placer($personne, $personne->getNom(), Affectation::PAR_AGENT);
            $this->em->persist($affectation);
        }
        $this->em->flush();

        return ['ecrites' => \count($nouvelles), 'ignorees' => $ignorees];
    }

    /**
     * Trimestre délié : les places libres sont remplies dans la base seule.
     *
     * @param array<string, array<int, list<Personne>>> $choix
     *
     * @return array{ecrites: int, ignorees: int}
     */
    private function remplirDansLaBase(Trimestre $trimestre, array $choix): array
    {
        $postes = [];
        foreach ($this->postes->enOrdre() as $poste) {
            $postes[$poste->getId()] = $poste;
        }
        $ecrites = $ignorees = 0;
        foreach ($choix as $date => $parPoste) {
            foreach ($parPoste as $idPoste => $personnes) {
                $poste = $postes[$idPoste] ?? null;
                if (null === $poste) {
                    $ignorees += \count($personnes);
                    continue;
                }
                $places = $this->affectations->findBy(['trimestre' => $trimestre, 'date' => new \DateTimeImmutable($date), 'poste' => $poste]);
                $noms = array_map(fn (Affectation $a) => Texte::nom($a->getNomDansLeSheet()), $places);
                $position = [] === $places ? 0 : max(array_map(fn (Affectation $a) => $a->getPosition(), $places)) + 1;
                foreach ($personnes as $personne) {
                    if (\count($noms) >= $poste->getPlaces() || \in_array($personne->getNom(), $noms, true)) {
                        ++$ignorees;
                        continue;
                    }
                    $affectation = new Affectation($trimestre, new \DateTimeImmutable($date), $poste, $position++);
                    $affectation->placer($personne, $personne->getNom(), Affectation::PAR_AGENT);
                    $this->em->persist($affectation);
                    $noms[] = $personne->getNom();
                    ++$ecrites;
                }
            }
        }
        $this->em->flush();

        return ['ecrites' => $ecrites, 'ignorees' => $ignorees];
    }

    /**
     * Sans tiret inutile à la fin, sauf s'il évite qu'un prénom composé seul
     * dans la case soit relu comme deux personnes.
     *
     * @param list<?string> $noms un par place
     */
    private static function texteDeLaCase(array $noms): string
    {
        $courts = $noms;
        while ([] !== $courts && null === end($courts)) {
            array_pop($courts);
        }
        $texte = Texte::joindre($courts);

        return Texte::parPlace($texte, \count($noms)) === $courts ? $texte : Texte::joindre($noms);
    }

    /**
     * Les noms d'une case qui reviennent à un poste. Quand plusieurs postes ont la
     * même ligne, chacun prend ses places dans l'ordre d'affichage ; le dernier
     * prend aussi les noms en trop.
     *
     * @param list<Poste> $postes dans l'ordre d'affichage
     *
     * @return array<int, ?string> rang dans la case => nom
     */
    private static function nomsDuPoste(string $texte, Poste $poste, array $postes): array
    {
        $groupe = self::groupe($poste, $postes);
        $debut = 0;
        foreach ($groupe as $autre) {
            if ($autre === $poste) {
                break;
            }
            $debut += $autre->getPlaces();
        }
        $total = array_sum(array_map(fn (Poste $r) => $r->getPlaces(), $groupe));

        return \array_slice(Texte::parPlace($texte, $total), $debut, $poste === end($groupe) ? null : $poste->getPlaces(), true);
    }

    /**
     * Les cases d'un poste à l'import : [texte, est une note]. Une case qui déborde
     * (plus de morceaux que de places) et contient une note, comme une assemblée
     * écrite sur plusieurs lignes, devient une seule note pour chaque poste de
     * la ligne. Sinon, chaque morceau est une personne ou une note.
     *
     * @param list<Poste> $postes
     *
     * @return array<int, array{string, bool}|null>
     */
    private function casesDuPoste(string $texte, Poste $poste, array $postes): array
    {
        $groupe = self::groupe($poste, $postes);
        $total = array_sum(array_map(fn (Poste $r) => $r->getPlaces(), $groupe));
        $morceaux = array_values(array_filter(Texte::parPlace($texte, $total), static fn (?string $m) => null !== $m));
        if (\count($morceaux) > $total && [] !== array_filter($morceaux, fn (string $m) => null === $this->trouverPersonne($m) && $this->notes->estUneNote($m))) {
            return [0 => [Texte::note($texte), true]];
        }

        return array_map(fn (?string $m) => null === $m ? null : [$m, null === $this->trouverPersonne($m) && $this->notes->estUneNote($m)], self::nomsDuPoste($texte, $poste, $postes));
    }

    /**
     * @param list<Poste> $postes
     *
     * @return list<Poste> les postes qui se partagent la même ligne
     */
    private static function groupe(Poste $poste, array $postes): array
    {
        return array_values(array_filter($postes, fn (Poste $r) => $r->partageSaLigneAvec($poste)));
    }

    /** @param array<int, array{string, bool}|null> $cases */
    private function appliquer(Trimestre $trimestre, Poste $poste, string $date, array $cases, Rapport $rapport, bool $premierImport): void
    {
        // Une erreur de formule (« #REF! ») n'est ni une personne ni une note.
        $cases = array_values(array_filter($cases, static fn (?array $c) => null !== $c && !str_starts_with(trim($c[0]), '#')));
        $noms = array_map(static fn (array $c) => $c[1] ? Texte::note($c[0]) : Texte::nom($c[0]), $cases);
        $estNote = array_map(static fn (array $c) => $c[1], $cases);
        $existantes = $this->affectations->findBy(
            ['trimestre' => $trimestre, 'poste' => $poste, 'date' => new \DateTimeImmutable($date)],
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
            $note = $estNote[$p] ?? false;
            if (null !== $affectation && null !== $nom && Texte::nom($avant) === Texte::nom($nom) && $affectation->estUneNote() === $note) {
                continue;
            }
            if (!$premierImport) {
                $rapport->changements[] = new Changement($date, $poste, $avant, $nom);
            }
            if (null === $nom) {
                $this->em->remove($affectation);
                continue;
            }
            if (null === $affectation) {
                $affectation = new Affectation($trimestre, new \DateTimeImmutable($date), $poste, $p);
                $this->em->persist($affectation);
            }
            if ($note) {
                $affectation->noter($nom);
            } else {
                $affectation->placer($this->personne($nom, $poste, $trimestre, $date, $rapport, $premierImport), $nom, Affectation::PAR_SHEET);
            }
        }
    }

    /**
     * Seules les personnes déjà connues de germ sont placées ; un nom inconnu est
     * signalé, jamais inventé. Au premier import d'un trimestre ou d'un poste,
     * chaque personne reconnue reçoit le rôle qu'elle tient ; ensuite, une
     * personne placée sans avoir le rôle est signalée.
     */
    private function personne(string $nom, Poste $poste, Trimestre $trimestre, string $date, Rapport $rapport, bool $premierImport): ?Personne
    {
        // Le Sheet ne crée jamais de personne : il contient aussi des notes et des
        // horaires. Un nom inconnu va dans « À vérifier », à créer ou à écarter.
        $personne = $this->trouverPersonne($nom);
        if (null === $personne) {
            // Pas d'alerte en base : la page Planning propose de créer la personne ou
            // de l'associer, tant que la place n'a personne (voir NomsInconnus).
            $rapport->alertes[] = sprintf(
                'Le %s, %s : « %s » ne correspond à personne de connu.',
                self::dateLisible($date), mb_strtolower($poste->getLibelle()), $nom,
            );

            return null;
        }
        if ($premierImport) {
            $personne->ajouterPoste($poste);
        } elseif (!$personne->aLePoste($poste)) {
            // Comme pour un nom inconnu, la page Planning propose quoi faire (voir PostesManquants).
            $rapport->alertes[] = sprintf(
                'Le %s, %s : %s n’a pas ce rôle.',
                self::dateLisible($date), mb_strtolower($poste->getLibelle()), $personne->getNom(),
            );
        }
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

    private function copie(Trimestre $trimestre, Poste $poste, string $date): ?CelluleSynchronisee
    {
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entite) {
            if ($entite instanceof CelluleSynchronisee && $entite->correspondA($trimestre, $poste, $date)) {
                return $entite;
            }
        }

        return $this->cellules->findOneBy(['trimestre' => $trimestre, 'poste' => $poste, 'date' => new \DateTimeImmutable($date)]);
    }

    private function nouvelleCopie(Trimestre $trimestre, Poste $poste, string $date): CelluleSynchronisee
    {
        $copie = new CelluleSynchronisee($trimestre, $poste, new \DateTimeImmutable($date));
        $this->em->persist($copie);

        return $copie;
    }

    private function alerter(Trimestre $trimestre, Rapport $rapport, string $message): void
    {
        $rapport->alertes[] = $message;
        $this->em->persist(new Alerte($trimestre, $message));
    }

    /** « samedi 2 janv. » ; une autre langue de l'interface pour une page (les messages de l'assistant sont en français). */
    public static function dateLisible(string $date, string $langue = 'fr'): string
    {
        if ('fr' !== $langue) {
            return \App\Langue\Dates::jour($date, $langue);
        }
        static $mois = ['', 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
        $d = new \DateTimeImmutable($date);

        static $jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];

        return sprintf('%s %d %s', $jours[(int) $d->format('w')], (int) $d->format('j'), $mois[(int) $d->format('n')]);
    }
}
