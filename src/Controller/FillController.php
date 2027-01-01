<?php

namespace App\Controller;

use App\Entity\Quarter;
use App\Language\Phrases;
use App\Language\Translatable;
use App\Planning\Filling\Proposal;
use App\Planning\Sync\Synchronizer;
use App\Repository\AssignmentRepository;
use App\Repository\PersonRepository;
use App\Repository\DutyRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/** Aperçu modifiable d'un remplissage, puis écriture dans le Google Sheet. */
final class FillController extends AbstractController
{
    #[Route(['fr' => '/remplissage/{id}', 'en' => '/en/fill/{id}', 'de' => '/de/ausfuellen/{id}', 'es' => '/es/rellenar/{id}', 'pt' => '/pt/preencher/{id}'], name: 'fill', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function fill(\App\Entity\Quarter $quarter, Request $request, Proposal $proposal, Synchronizer $synchronizer, \App\Repository\DutyRepository $duties, \App\Repository\PersonRepository $people, \App\Repository\AssignmentRepository $assignments, ClockInterface $clock, \App\Security\Scope $scope): Response
    {
        $today = $clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        // Un responsable de département ne propose et n'écrit que ses postes.
        $dutyList = $scope->duties($duties->inOrder());
        $peopleList = $people->findBy([], ['name' => 'ASC']);
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('remplissage', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $byId = [];
            foreach ($peopleList as $p) {
                $byId[$p->getId()] = $p;
            }
            $input = $request->request->all('choix');
            $choices = $toWrite = [];
            foreach ($proposal->freeSlots($quarter, $today) as $date => $byDuty) {
                foreach ($dutyList as $duty) {
                    for ($i = 0; $i < ($byDuty[$duty->getId()] ?? 0); ++$i) {
                        $person = $byId[(int) ($input[$date][$duty->getId()][$i] ?? 0)] ?? null;
                        $person = $person?->canHold($duty) ? $person : null;
                        $choices[$date][$duty->getId()][] = $person;
                        if (null !== $person) {
                            $toWrite[$date][$duty->getId()][] = $person;
                        }
                    }
                }
            }
            try {
                $result = $synchronizer->fill($quarter, $toWrite);
                $this->addFlash($result['ecrites'] > 0 ? 'success' : 'error', new Phrases(
                    $quarter->isLinked() ? t('%n% place(s) filled in the Google Sheet.', ['%n%' => $result['ecrites']]) : t('%n% place(s) filled in the schedule.', ['%n%' => $result['ecrites']]),
                    $result['ignorees'] > 0 ? t('%n% left aside: the cell was filled in the meantime, contains other text, or does not exist in the Sheet.', ['%n%' => $result['ignorees']]) : null,
                ));

                return $this->redirectToRoute('schedule', ['trimestre' => $quarter->getId()]);
            } catch (\Throwable $e) {
                // On garde les choix à l'écran.
                $error = t('The Google Sheet could not be filled: %erreur%', ['%erreur%' => Translatable::of($e)]);
            }
        } else {
            $choices = $proposal->propose($quarter, $today);
        }
        $ids = array_map(static fn ($p) => $p->getId(), $dutyList);
        foreach ($choices as $date => $byDuty) {
            $choices[$date] = array_intersect_key($byDuty, array_flip($ids));
            if ([] === $choices[$date]) {
                unset($choices[$date]);
            }
        }

        $alreadyPlaced = $total = [];
        foreach ($assignments->findBy(['quarter' => $quarter], ['position' => 'ASC']) as $a) {
            $alreadyPlaced[$a->getDate()->format('Y-m-d')][$a->getDuty()->getId()][] = $a->getPerson()?->getName() ?? $a->getNameInSheet();
            if (null !== $a->getPerson()) {
                $total[$a->getPerson()->getName()] = ($total[$a->getPerson()->getName()] ?? 0) + 1;
            }
        }
        $lacking = 0;
        foreach ($choices as $byDuty) {
            foreach (array_merge(...array_values($byDuty)) as $person) {
                if (null === $person) {
                    ++$lacking;
                } else {
                    $total[$person->getName()] = ($total[$person->getName()] ?? 0) + 1;
                }
            }
        }
        arsort($total);
        $dates = [];
        foreach (array_keys($choices) as $date) {
            $dates[$date] = Synchronizer::readableDate($date, $request->getLocale());
        }

        return $this->render('fill/preview.html.twig', [
            'trimestre' => $quarter,
            'postes' => $dutyList,
            'personnes' => $peopleList,
            'choix' => $choices,
            'dates' => $dates,
            'deja' => $alreadyPlaced,
            'total' => $total,
            'manque' => $lacking,
            'erreur' => $error,
        ], new Response(status: null === $error ? 200 : 502));
    }
}
