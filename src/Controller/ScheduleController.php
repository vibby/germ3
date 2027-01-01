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
    public function home(Request $request, \App\Repository\QuarterRepository $quarters, \App\Repository\AssignmentRepository $assignments, \App\Repository\AlertRepository $alerts, \App\Repository\DutyRepository $duties, QuarterGenerator $generator, ClockInterface $clock, UnknownNames $unknown, MissingDuties $missing, Proposal $proposal, \App\Repository\PersonRepository $people, \App\Google\GoogleAuthorization $google, Scope $scope, TranslatorInterface $translator): Response
    {
        $super = $scope->isSuperAdmin();
        $quarter = $request->query->has('trimestre')
            ? $quarters->find($request->query->getInt('trimestre'))
            : $quarters->findOneBy([], ['id' => 'DESC']);

        $today = $clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        $rows = [];
        $pastOnes = 0;
        $dutyList = [];
        if (null !== $quarter) {
            $slots = [];
            $dutyList = $scope->duties($duties->inOrder());
            foreach ($assignments->findBy(['quarter' => $quarter]) as $a) {
                $slots[$a->getDate()->format('Y-m-d')][$a->getDuty()->getKey()][$a->getPosition()] = $a;
            }
            $open = false;
            foreach ($quarter->getSaturdays() as $date) {
                // Les semaines finies (vendredi qui suit leur samedi passé) ne sont pas affichées.
                if ($date < $today->modify('-6 days')->format('Y-m-d')) {
                    ++$pastOnes;
                    continue;
                }
                // Une semaine : ses événements, chacun avec ses postes et leurs places.
                $events = [];
                $tally = ['places' => 0, 'confirme' => 0, 'attente' => 0, 'vide' => 0];
                foreach ($dutyList as $duty) {
                    $event = $duty->getEvent();
                    $day = $duty->dateForSaturday($date);
                    $events[$event->getId()] ??= ['evenement' => $event, 'date' => Synchronizer::readableDate($day, $request->getLocale()), 'postes' => []];
                    $boxes = [];
                    for ($p = 0; $p < $duty->getPlaces(); ++$p) {
                        $a = $slots[$day][$duty->getKey()][$p] ?? null;
                        $boxes[] = $a;
                        // Une note (« Baptême »…) n'est pas une place à tenir.
                        if (true === $a?->isNote()) {
                            continue;
                        }
                        ++$tally['places'];
                        match (true) {
                            null === $a?->getPerson() || Status::Refused === $a->getStatus() => ++$tally['vide'],
                            Status::Confirmed === $a->getStatus() => ++$tally['confirme'],
                            default => ++$tally['attente'],
                        };
                    }
                    $events[$event->getId()]['postes'][] = ['poste' => $duty, 'places' => $boxes];
                }
                // La semaine en cours (jusqu'au vendredi qui suit son samedi), ou sinon la prochaine, est ouverte.
                $toOpen = !$open && $date >= $today->modify('-6 days')->format('Y-m-d');
                $open = $open || $toOpen;
                $rows[] = [
                    'date' => Synchronizer::readableDate($date, $request->getLocale()),
                    'semaine' => self::week($date, $request->getLocale(), $translator),
                    'jour' => $date,
                    'a_venir' => $date >= $today->format('Y-m-d'),
                    'ouverte' => $toOpen,
                    'compte' => $tally,
                    'evenements' => array_values($events),
                ];
            }
        }

        $following = null === $quarter ? null : $generator->nextPeriod($quarter);

        return $this->render('schedule/home.html.twig', [
            'trimestre' => $quarter,
            'postes' => $dutyList,
            'suivant' => $following,
            'suivant_proche' => $following?->isNear($today) ?? false,
            'suivant_existe' => null === $quarter ? null : $generator->alreadyGenerated($quarter),
            'lignes' => $rows,
            'selecteur_pret' => null !== $quarter && !$quarter->isLinked() && $google->pickerReady(),
            'passees' => $pastOnes,
            // Reconnaître un nom, donner un rôle : des fiches de personnes, donc pour un super admin.
            'inconnus' => null === $quarter || !$super ? [] : $unknown->of($quarter),
            'manquants' => null === $quarter || !$super ? [] : $missing->of($quarter),
            'a_remplir' => null !== $quarter && self::remainingToFill($proposal->freeSlots($quarter, $today), $dutyList),
            'personnes' => $super ? $people->findBy([], ['name' => 'ASC']) : [],
            'alertes' => null === $quarter ? [] : $scope->alerts($alerts->findBy(['quarter' => $quarter, 'handledAt' => null], ['id' => 'DESC'])),
            'super' => $super,
            'departement' => $scope->department(),
        ]);
    }

    #[Route(['fr' => '/alertes/{id}/traiter', 'en' => '/en/alerts/{id}/resolve', 'de' => '/de/warnungen/{id}/erledigen', 'es' => '/es/alertas/{id}/resolver', 'pt' => '/pt/alertas/{id}/resolver'], name: 'alert_resolve', methods: ['POST'])]
    public function resolveAlert(\App\Entity\Alert $alert, Request $request, EntityManagerInterface $em, Scope $scope): Response
    {
        if (!$this->isCsrfTokenValid('alerte', (string) $request->request->get('_token')) || [] === $scope->alerts([$alert])) {
            throw $this->createAccessDeniedException();
        }
        $alert->handle();
        $em->flush();

        return $this->redirectToRoute('schedule', ['trimestre' => $alert->getQuarter()?->getId()]);
    }

    /**
     * @param array<string, array<int, int>> $free  date => id du poste => places libres
     * @param list<\App\Entity\Duty>       $duties
     */
    private static function remainingToFill(array $free, array $duties): bool
    {
        foreach ($free as $byDuty) {
            foreach ($duties as $duty) {
                if (($byDuty[$duty->getId()] ?? 0) > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /** « Semaine du 2 janvier 2027 », « Semaine du 1er mai 2027 ». */
    private static function week(string $saturday, string $language, TranslatorInterface $translator): string
    {
        if ('fr' !== $language) {
            return $translator->trans('Week of %date%', ['%date%' => \App\Language\Dates::full($saturday, $language)]);
        }
        static $month = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $d = new \DateTimeImmutable($saturday);
        $day = (int) $d->format('j');

        return sprintf('Semaine du %s %s %s', 1 === $day ? '1er' : $day, $month[(int) $d->format('n')], $d->format('Y'));
    }
}
