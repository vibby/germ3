<?php

namespace App\Controller;

use App\Entity\Alert;
use App\Entity\Quarter;
use App\Planning\Filling\Proposal;
use App\Planning\Status;
use App\Planning\Sync\UnknownNames;
use App\Planning\Sync\MissingDuties;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterGenerator;
use App\Repository\AssignmentRepository;
use App\Repository\AlertRepository;
use App\Repository\PersonRepository;
use App\Repository\DutyRepository;
use App\Repository\QuarterRepository;
use App\Security\Scope;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ScheduleController extends AbstractController
{
    #[Route(['fr' => '/planning', 'en' => '/en/schedule', 'de' => '/de/dienstplan', 'es' => '/es/planificacion', 'pt' => '/pt/escala'], name: 'schedule', methods: ['GET'])]
    public function home(Request $request, \App\Repository\QuarterRepository $trimestres, \App\Repository\AssignmentRepository $affectations, \App\Repository\AlertRepository $alertes, \App\Repository\DutyRepository $postes, QuarterGenerator $generateur, ClockInterface $horloge, UnknownNames $inconnus, MissingDuties $manquants, Proposal $proposition, \App\Repository\PersonRepository $personnes, \App\Google\GoogleAuthorization $google, Scope $perimetre, TranslatorInterface $traducteur): Response
    {
        $super = $perimetre->isSuperAdmin();
        $trimestre = $request->query->has('trimestre')
            ? $trimestres->find($request->query->getInt('trimestre'))
            : $trimestres->findOneBy([], ['id' => 'DESC']);

        $aujourdhui = $horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        $lignes = [];
        $passees = 0;
        $listePostes = [];
        if (null !== $trimestre) {
            $places = [];
            $listePostes = $perimetre->duties($postes->enOrdre());
            foreach ($affectations->findBy(['quarter' => $trimestre]) as $a) {
                $places[$a->getDate()->format('Y-m-d')][$a->getDuty()->getKey()][$a->getPosition()] = $a;
            }
            $ouverte = false;
            foreach ($trimestre->getSaturdays() as $date) {
                // Les semaines finies (vendredi qui suit leur samedi passé) ne sont pas affichées.
                if ($date < $aujourdhui->modify('-6 days')->format('Y-m-d')) {
                    ++$passees;
                    continue;
                }
                // Une semaine : ses événements, chacun avec ses postes et leurs places.
                $evenements = [];
                $compte = ['places' => 0, 'confirme' => 0, 'attente' => 0, 'vide' => 0];
                foreach ($listePostes as $poste) {
                    $evenement = $poste->getEvent();
                    $jour = $poste->dateForSaturday($date);
                    $evenements[$evenement->getId()] ??= ['evenement' => $evenement, 'date' => Synchronizer::readableDate($jour, $request->getLocale()), 'postes' => []];
                    $cases = [];
                    for ($p = 0; $p < $poste->getPlaces(); ++$p) {
                        $a = $places[$jour][$poste->getKey()][$p] ?? null;
                        $cases[] = $a;
                        // Une note (« Baptême »…) n'est pas une place à tenir.
                        if (true === $a?->isNote()) {
                            continue;
                        }
                        ++$compte['places'];
                        match (true) {
                            null === $a?->getPerson() || Status::Refused === $a->getStatus() => ++$compte['vide'],
                            Status::Confirmed === $a->getStatus() => ++$compte['confirme'],
                            default => ++$compte['attente'],
                        };
                    }
                    $evenements[$evenement->getId()]['postes'][] = ['poste' => $poste, 'places' => $cases];
                }
                // La semaine en cours (jusqu'au vendredi qui suit son samedi), ou sinon la prochaine, est ouverte.
                $ouvrir = !$ouverte && $date >= $aujourdhui->modify('-6 days')->format('Y-m-d');
                $ouverte = $ouverte || $ouvrir;
                $lignes[] = [
                    'date' => Synchronizer::readableDate($date, $request->getLocale()),
                    'semaine' => self::week($date, $request->getLocale(), $traducteur),
                    'jour' => $date,
                    'a_venir' => $date >= $aujourdhui->format('Y-m-d'),
                    'ouverte' => $ouvrir,
                    'compte' => $compte,
                    'evenements' => array_values($evenements),
                ];
            }
        }

        $suivant = null === $trimestre ? null : $generateur->nextPeriod($trimestre);

        return $this->render('planning/accueil.html.twig', [
            'trimestre' => $trimestre,
            'postes' => $listePostes,
            'suivant' => $suivant,
            'suivant_proche' => $suivant?->isNear($aujourdhui) ?? false,
            'suivant_existe' => null === $trimestre ? null : $generateur->alreadyGenerated($trimestre),
            'lignes' => $lignes,
            'selecteur_pret' => null !== $trimestre && !$trimestre->isLinked() && $google->pickerReady(),
            'passees' => $passees,
            // Reconnaître un nom, donner un rôle : des fiches de personnes, donc pour un super admin.
            'inconnus' => null === $trimestre || !$super ? [] : $inconnus->of($trimestre),
            'manquants' => null === $trimestre || !$super ? [] : $manquants->of($trimestre),
            'a_remplir' => null !== $trimestre && self::remainingToFill($proposition->freeSlots($trimestre, $aujourdhui), $listePostes),
            'personnes' => $super ? $personnes->findBy([], ['name' => 'ASC']) : [],
            'alertes' => null === $trimestre ? [] : $perimetre->alerts($alertes->findBy(['quarter' => $trimestre, 'handledAt' => null], ['id' => 'DESC'])),
            'super' => $super,
            'departement' => $perimetre->department(),
        ]);
    }

    #[Route(['fr' => '/alertes/{id}/traiter', 'en' => '/en/alerts/{id}/resolve', 'de' => '/de/warnungen/{id}/erledigen', 'es' => '/es/alertas/{id}/resolver', 'pt' => '/pt/alertas/{id}/resolver'], name: 'alert_resolve', methods: ['POST'])]
    public function resolveAlert(\App\Entity\Alert $alerte, Request $request, EntityManagerInterface $em, Scope $perimetre): Response
    {
        if (!$this->isCsrfTokenValid('alerte', (string) $request->request->get('_token')) || [] === $perimetre->alerts([$alerte])) {
            throw $this->createAccessDeniedException();
        }
        $alerte->handle();
        $em->flush();

        return $this->redirectToRoute('schedule', ['trimestre' => $alerte->getQuarter()?->getId()]);
    }

    /**
     * @param array<string, array<int, int>> $libres  date => id du poste => places libres
     * @param list<\App\Entity\Duty>       $postes
     */
    private static function remainingToFill(array $libres, array $postes): bool
    {
        foreach ($libres as $parPoste) {
            foreach ($postes as $poste) {
                if (($parPoste[$poste->getId()] ?? 0) > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /** « Semaine du 2 janvier 2027 », « Semaine du 1er mai 2027 ». */
    private static function week(string $samedi, string $langue, TranslatorInterface $traducteur): string
    {
        if ('fr' !== $langue) {
            return $traducteur->trans('Week of %date%', ['%date%' => \App\Language\Dates::full($samedi, $langue)]);
        }
        static $mois = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $d = new \DateTimeImmutable($samedi);
        $jour = (int) $d->format('j');

        return sprintf('Semaine du %s %s %s', 1 === $jour ? '1er' : $jour, $mois[(int) $d->format('n')], $d->format('Y'));
    }
}
