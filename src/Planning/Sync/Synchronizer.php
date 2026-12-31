<?php

namespace App\Planning\Sync;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\SyncedCell;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Google\SheetsClient;
use App\Language\Impossible;
use App\Planning\Grid\ReadGrid;
use App\Planning\Grid\GridReader;
use App\Planning\Grid\Text;
use App\Entity\Duty;
use App\Planning\Status;
use App\Repository\AssignmentRepository;
use App\Repository\SyncedCellRepository;
use App\Repository\PersonRepository;
use App\Repository\DutyRepository;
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
final class Synchronizer
{
    public function __construct(
        private readonly SheetsClient $sheets,
        private readonly GridReader $reader,
        private readonly EntityManagerInterface $em,
        private readonly \App\Repository\SyncedCellRepository $cells,
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly \App\Repository\PersonRepository $people,
        private readonly \App\Repository\DutyRepository $duties,
        private readonly \App\Repository\QuarterRepository $quarters,
        private readonly KnownNotes $notes,
    ) {
    }

    /** Sheet → base. Rien pour un trimestre délié. */
    public function pull(\App\Entity\Quarter $trimestre): Report
    {
        $rapport = new Report();
        if (!$trimestre->isLinked()) {
            return $rapport;
        }
        // Au premier import, et tant que la base ne connaît personne, chaque
        // personne reconnue reçoit le rôle qu'elle tient.
        $rapport->firstSync = null === $trimestre->getLastSync() || 0 === $this->people->count([]);
        $postes = $this->duties->enOrdre();
        $grille = $this->reader->read($this->sheets->read($trimestre->getSpreadsheetId()), $postes);

        // Deux Sheets sur les mêmes dates feraient deux plannings et des rappels en double.
        foreach ($this->quarters->findAll() as $autre) {
            $communs = array_intersect($grille->saturdays(), $autre->getSaturdays());
            if ($autre !== $trimestre && [] !== $communs) {
                throw Impossible::translatable('ses dates (dont le %date%) sont déjà celles du trimestre « %trimestre% ». Un seul Google Sheet par période.', ['%date%' => self::readableDate(reset($communs)), '%trimestre%' => $autre->getLabel()]);
            }
        }
        $trimestre->setSaturdays($grille->saturdays());
        $trimestre->setPrograms($grille->programs);

        foreach ($postes as $poste) {
            if (!isset($grille->rows[$poste->getKey()])) {
                $this->alert($trimestre, $rapport, sprintf('La ligne « %s » est introuvable dans le Sheet.', $poste->getLabel()));
                continue;
            }
            // Un poste ajouté après coup est importé comme un nouveau trimestre.
            $premierImport = $rapport->firstSync || 0 === $this->cells->count(['quarter' => $trimestre, 'duty' => $poste]);
            foreach ($grille->saturdays() as $date) {
                ++$rapport->cellsRead;
                $texte = $grille->text($poste, $date);
                $copie = $this->copy($trimestre, $poste, $date);
                if (null !== $copie && $copie->getValue() === $texte) {
                    continue;
                }
                // La colonne est celle du samedi ; l'affectation a la date de l'événement.
                $this->apply($trimestre, $poste, $poste->dateForSaturday($date), $this->dutyCells($texte, $poste, $postes), $rapport, $premierImport);
                ($copie ?? $this->newCopy($trimestre, $poste, $date))->setValue($texte);
            }
        }

        $trimestre->setLastSync(new \DateTimeImmutable());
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
    public function replace(\App\Entity\Assignment $affectation, \App\Entity\Person $remplacant, Status $statut = Status::Confirmed): bool
    {
        $trimestre = $affectation->getQuarter();
        $poste = $affectation->getDuty();
        $date = $affectation->getDate()->format('Y-m-d');
        if (!$remplacant->canTakeDuty($poste)) {
            throw Impossible::translatable('%nom% n’a pas le rôle « %poste% ».', ['%nom%' => $remplacant->getName(), '%poste%' => $poste->getLabel()]);
        }
        if (!$trimestre->isLinked()) {
            $affectation->assign($remplacant, $remplacant->getName(), \App\Entity\Assignment::BY_AGENT, $statut);
            $this->em->flush();

            return true;
        }

        $postes = $this->duties->enOrdre();
        $grille = $this->reader->read($this->sheets->read($trimestre->getSpreadsheetId()), $postes);
        $samedi = $poste->saturdayOf($date);
        $texte = $grille->text($poste, $samedi);
        $copie = $this->copy($trimestre, $poste, $samedi);
        $a1 = $grille->a1($poste, $samedi);

        $noms = array_map(fn (?string $n) => Text::name($n ?? ''), self::dutyNames($texte, $poste, $postes));
        $index = array_search(Text::name($affectation->getNameInSheet()), $noms, true);

        if (null === $a1 || null === $copie || $copie->getValue() !== $texte || false === $index) {
            $this->em->persist(new \App\Entity\Alert($trimestre, sprintf(
                'Le %s, %s : le Sheet a été modifié entre-temps, le remplacement de %s par %s n’a pas été écrit. La modification du Sheet est conservée.',
                self::readableDate($date), mb_strtolower($poste->getLabel()), $affectation->getNameInSheet(), $remplacant->getName(),
            ), $poste));
            $this->em->flush();
            $this->pull($trimestre);

            return false;
        }

        $groupe = self::group($poste, $postes);
        $lignes = Text::bySlot($texte, array_sum(array_map(fn (\App\Entity\Duty $r) => $r->getPlaces(), $groupe)));
        $lignes[$index] = $remplacant->getName();
        $nouveauTexte = Text::join($lignes);

        $this->sheets->write($trimestre->getSpreadsheetId(), $a1, $nouveauTexte);
        foreach ($groupe as $r) {
            $this->copy($trimestre, $r, $samedi)?->setValue($nouveauTexte);
        }
        $affectation->assign($remplacant, $remplacant->getName(), \App\Entity\Assignment::BY_AGENT, $statut);
        $this->em->flush();

        return true;
    }

    /**
     * base → Sheet : ajoute des personnes aux places libres, en une seule écriture.
     *
     * Relit d'abord le Sheet. Un nom déjà écrit n'est jamais remplacé : une
     * personne pour qui il ne reste plus de place est laissée de côté.
     *
     * @param array<string, array<int, list<\App\Entity\Person>>> $choix date => identifiant de poste => personnes
     *
     * @return array{ecrites: int, ignorees: int}
     */
    public function fill(\App\Entity\Quarter $trimestre, array $choix): array
    {
        if (!$trimestre->isLinked()) {
            return $this->fillInDatabase($trimestre, $choix);
        }
        $this->pull($trimestre);
        $postes = $this->duties->enOrdre();
        $grille = $this->reader->read($this->sheets->read($trimestre->getSpreadsheetId()), $postes);
        $cellules = $copies = $nouvelles = [];
        $ignorees = 0;
        foreach ($choix as $date => $parPoste) {
            foreach ($postes as $poste) {
                $groupe = self::group($poste, $postes);
                $demandes = array_sum(array_map(fn (\App\Entity\Duty $r) => \count($parPoste[$r->getId()] ?? []), $groupe));
                // Une case partagée est traitée une fois, avec son premier poste.
                if ($groupe[0] !== $poste || 0 === $demandes) {
                    continue;
                }
                $samedi = $poste->saturdayOf($date);
                $a1 = $grille->a1($poste, $samedi);
                $texte = $grille->text($poste, $samedi);
                if (null === $a1 || $this->copy($trimestre, $poste, $samedi)?->getValue() !== $texte) {
                    $ignorees += $demandes;
                    continue;
                }
                $case = [];
                $ajouts = [];
                foreach ($groupe as $r) {
                    $noms = array_values(array_filter(self::dutyNames($texte, $r, $postes), static fn (?string $n) => null !== $n));
                    foreach ($parPoste[$r->getId()] ?? [] as $personne) {
                        if (\count($noms) >= $r->getPlaces() || \in_array($personne->getName(), array_map([Text::class, 'name'], $noms), true)) {
                            ++$ignorees;
                            continue;
                        }
                        $ajouts[] = [$r, $date, \count(array_filter($noms, [Text::class, 'isPerson'])), $personne];
                        $noms[] = $personne->getName();
                    }
                    array_push($case, ...array_pad($noms, $r->getPlaces(), null));
                }
                if ([] === $ajouts) {
                    continue;
                }
                $cellules[$a1] = self::cellText($case);
                array_push($nouvelles, ...$ajouts);
                foreach ($groupe as $r) {
                    $copies[] = [$this->copy($trimestre, $r, $samedi), $cellules[$a1]];
                }
            }
        }
        if ([] === $cellules) {
            return ['ecrites' => 0, 'ignorees' => $ignorees];
        }

        $this->sheets->writeMany($trimestre->getSpreadsheetId(), $cellules);
        foreach ($copies as [$copie, $valeur]) {
            $copie?->setValue($valeur);
        }
        foreach ($nouvelles as [$poste, $date, $position, $personne]) {
            $affectation = new \App\Entity\Assignment($trimestre, new \DateTimeImmutable($date), $poste, $position);
            $affectation->assign($personne, $personne->getName(), \App\Entity\Assignment::BY_AGENT);
            $this->em->persist($affectation);
        }
        $this->em->flush();

        return ['ecrites' => \count($nouvelles), 'ignorees' => $ignorees];
    }

    /**
     * Trimestre délié : les places libres sont remplies dans la base seule.
     *
     * @param array<string, array<int, list<\App\Entity\Person>>> $choix
     *
     * @return array{ecrites: int, ignorees: int}
     */
    private function fillInDatabase(\App\Entity\Quarter $trimestre, array $choix): array
    {
        $postes = [];
        foreach ($this->duties->enOrdre() as $poste) {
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
                $places = $this->assignments->findBy(['quarter' => $trimestre, 'date' => new \DateTimeImmutable($date), 'duty' => $poste]);
                $noms = array_map(fn (\App\Entity\Assignment $a) => Text::name($a->getNameInSheet()), $places);
                $position = [] === $places ? 0 : max(array_map(fn (\App\Entity\Assignment $a) => $a->getPosition(), $places)) + 1;
                foreach ($personnes as $personne) {
                    if (\count($noms) >= $poste->getPlaces() || \in_array($personne->getName(), $noms, true)) {
                        ++$ignorees;
                        continue;
                    }
                    $affectation = new \App\Entity\Assignment($trimestre, new \DateTimeImmutable($date), $poste, $position++);
                    $affectation->assign($personne, $personne->getName(), \App\Entity\Assignment::BY_AGENT);
                    $this->em->persist($affectation);
                    $noms[] = $personne->getName();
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
    private static function cellText(array $noms): string
    {
        $courts = $noms;
        while ([] !== $courts && null === end($courts)) {
            array_pop($courts);
        }
        $texte = Text::join($courts);

        return Text::bySlot($texte, \count($noms)) === $courts ? $texte : Text::join($noms);
    }

    /**
     * Les noms d'une case qui reviennent à un poste. Quand plusieurs postes ont la
     * même ligne, chacun prend ses places dans l'ordre d'affichage ; le dernier
     * prend aussi les noms en trop.
     *
     * @param list<\App\Entity\Duty> $postes dans l'ordre d'affichage
     *
     * @return array<int, ?string> rang dans la case => nom
     */
    private static function dutyNames(string $texte, \App\Entity\Duty $poste, array $postes): array
    {
        $groupe = self::group($poste, $postes);
        $debut = 0;
        foreach ($groupe as $autre) {
            if ($autre === $poste) {
                break;
            }
            $debut += $autre->getPlaces();
        }
        $total = array_sum(array_map(fn (\App\Entity\Duty $r) => $r->getPlaces(), $groupe));

        return \array_slice(Text::bySlot($texte, $total), $debut, $poste === end($groupe) ? null : $poste->getPlaces(), true);
    }

    /**
     * Les cases d'un poste à l'import : [texte, est une note]. Une case qui déborde
     * (plus de morceaux que de places) et contient une note, comme une assemblée
     * écrite sur plusieurs lignes, devient une seule note pour chaque poste de
     * la ligne. Sinon, chaque morceau est une personne ou une note.
     *
     * @param list<\App\Entity\Duty> $postes
     *
     * @return array<int, array{string, bool}|null>
     */
    private function dutyCells(string $texte, \App\Entity\Duty $poste, array $postes): array
    {
        $groupe = self::group($poste, $postes);
        $total = array_sum(array_map(fn (\App\Entity\Duty $r) => $r->getPlaces(), $groupe));
        $morceaux = array_values(array_filter(Text::bySlot($texte, $total), static fn (?string $m) => null !== $m));
        if (\count($morceaux) > $total && [] !== array_filter($morceaux, fn (string $m) => null === $this->findPerson($m) && $this->notes->isNote($m))) {
            return [0 => [Text::note($texte), true]];
        }

        return array_map(fn (?string $m) => null === $m ? null : [$m, null === $this->findPerson($m) && $this->notes->isNote($m)], self::dutyNames($texte, $poste, $postes));
    }

    /**
     * @param list<\App\Entity\Duty> $postes
     *
     * @return list<\App\Entity\Duty> les postes qui se partagent la même ligne
     */
    private static function group(\App\Entity\Duty $poste, array $postes): array
    {
        return array_values(array_filter($postes, fn (\App\Entity\Duty $r) => $r->sharesItsRowWith($poste)));
    }

    /** @param array<int, array{string, bool}|null> $cases */
    private function apply(\App\Entity\Quarter $trimestre, \App\Entity\Duty $poste, string $date, array $cases, Report $rapport, bool $premierImport): void
    {
        // Une erreur de formule (« #REF! ») n'est ni une personne ni une note.
        $cases = array_values(array_filter($cases, static fn (?array $c) => null !== $c && !str_starts_with(trim($c[0]), '#')));
        $noms = array_map(static fn (array $c) => $c[1] ? Text::note($c[0]) : Text::name($c[0]), $cases);
        $estNote = array_map(static fn (array $c) => $c[1], $cases);
        $existantes = $this->assignments->findBy(
            ['quarter' => $trimestre, 'duty' => $poste, 'date' => new \DateTimeImmutable($date)],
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
            $avant = $affectation?->getNameInSheet();
            if (null === $affectation && null === $nom) {
                continue;
            }
            $note = $estNote[$p] ?? false;
            if (null !== $affectation && null !== $nom && Text::name($avant) === Text::name($nom) && $affectation->isNote() === $note) {
                continue;
            }
            if (!$premierImport) {
                $rapport->changes[] = new Change($date, $poste, $avant, $nom);
            }
            if (null === $nom) {
                $this->em->remove($affectation);
                continue;
            }
            if (null === $affectation) {
                $affectation = new \App\Entity\Assignment($trimestre, new \DateTimeImmutable($date), $poste, $p);
                $this->em->persist($affectation);
            }
            if ($note) {
                $affectation->setNote($nom);
            } else {
                $affectation->assign($this->person($nom, $poste, $trimestre, $date, $rapport, $premierImport), $nom, \App\Entity\Assignment::BY_SHEET);
            }
        }
    }

    /**
     * Seules les personnes déjà connues de germ sont placées ; un nom inconnu est
     * signalé, jamais inventé. Au premier import d'un trimestre ou d'un poste,
     * chaque personne reconnue reçoit le rôle qu'elle tient ; ensuite, une
     * personne placée sans avoir le rôle est signalée.
     */
    private function person(string $nom, \App\Entity\Duty $poste, \App\Entity\Quarter $trimestre, string $date, Report $rapport, bool $premierImport): ?\App\Entity\Person
    {
        // Le Sheet ne crée jamais de personne : il contient aussi des notes et des
        // horaires. Un nom inconnu va dans « À vérifier », à créer ou à écarter.
        $personne = $this->findPerson($nom);
        if (null === $personne) {
            // Pas d'alerte en base : la page Planning propose de créer la personne ou
            // de l'associer, tant que la place n'a personne (voir NomsInconnus).
            $rapport->alerts[] = sprintf(
                'Le %s, %s : « %s » ne correspond à personne de connu.',
                self::readableDate($date), mb_strtolower($poste->getLabel()), $nom,
            );

            return null;
        }
        if ($premierImport) {
            $personne->addDuty($poste);
        } elseif (!$personne->canTakeDuty($poste)) {
            // Comme pour un nom inconnu, la page Planning propose quoi faire (voir PostesManquants).
            $rapport->alerts[] = sprintf(
                'Le %s, %s : %s n’a pas ce rôle.',
                self::readableDate($date), mb_strtolower($poste->getLabel()), $personne->getName(),
            );
        }
        $personne->addAlias($nom);

        return $personne;
    }

    private function findPerson(string $nom): ?\App\Entity\Person
    {
        // Les personnes créées pendant cette synchronisation ne sont pas encore en base.
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entite) {
            if ($entite instanceof \App\Entity\Person && $entite->answersTo($nom)) {
                return $entite;
            }
        }
        foreach ($this->people->findAll() as $p) {
            if ($p->answersTo($nom)) {
                return $p;
            }
        }

        return null;
    }

    private function copy(\App\Entity\Quarter $trimestre, \App\Entity\Duty $poste, string $date): ?\App\Entity\SyncedCell
    {
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entite) {
            if ($entite instanceof \App\Entity\SyncedCell && $entite->matches($trimestre, $poste, $date)) {
                return $entite;
            }
        }

        return $this->cells->findOneBy(['quarter' => $trimestre, 'duty' => $poste, 'date' => new \DateTimeImmutable($date)]);
    }

    private function newCopy(\App\Entity\Quarter $trimestre, \App\Entity\Duty $poste, string $date): \App\Entity\SyncedCell
    {
        $copie = new \App\Entity\SyncedCell($trimestre, $poste, new \DateTimeImmutable($date));
        $this->em->persist($copie);

        return $copie;
    }

    private function alert(\App\Entity\Quarter $trimestre, Report $rapport, string $message): void
    {
        $rapport->alerts[] = $message;
        $this->em->persist(new \App\Entity\Alert($trimestre, $message));
    }

    /** « samedi 2 janv. » ; une autre langue de l'interface pour une page (les messages de l'assistant sont en français). */
    public static function readableDate(string $date, string $langue = 'fr'): string
    {
        if ('fr' !== $langue) {
            return \App\Language\Dates::day($date, $langue);
        }
        static $mois = ['', 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
        $d = new \DateTimeImmutable($date);

        static $jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];

        return sprintf('%s %d %s', $jours[(int) $d->format('w')], (int) $d->format('j'), $mois[(int) $d->format('n')]);
    }
}
