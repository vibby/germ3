<?php

namespace App\Controller\Admin;

use App\Entity\Quarter;
use App\Language\Phrases;
use App\Language\Translatable;
use App\Planning\Filling\Proposal;
use App\Planning\Sync\Synchronizer;
use App\Repository\AssignmentRepository;
use App\Repository\DutyRepository;
use App\Repository\PersonRepository;
use App\Support\Values;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/** Editable preview of a filling, then writing into the Google Sheet. */
final class FillController extends AbstractController
{
    #[Route(['fr' => '/fr/remplissage/{id}', 'en' => '/en/fill/{id}', 'de' => '/de/ausfuellen/{id}', 'es' => '/es/rellenar/{id}', 'pt' => '/pt/preencher/{id}'], name: 'fill', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function fill(Quarter $quarter, Request $request, Proposal $proposal, Synchronizer $synchronizer, DutyRepository $duties, PersonRepository $people, AssignmentRepository $assignments, ClockInterface $clock, \App\Security\Scope $scope): Response
    {
        $today = $clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        // A department coordinator only suggests and writes their own positions.
        $dutyList = $scope->duties($duties->inOrder());
        $peopleList = $people->findBy([], ['name' => 'ASC']);
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('fill', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $byId = [];
            foreach ($peopleList as $p) {
                $byId[(int) $p->getId()] = $p;
            }
            $input = $request->request->all('choice');
            $choices = $toWrite = [];
            foreach ($proposal->freeSlots($quarter, $today) as $date => $byDuty) {
                foreach ($dutyList as $duty) {
                    $dutyId = (int) $duty->getId();
                    for ($i = 0; $i < ($byDuty[$dutyId] ?? 0); ++$i) {
                        $person = $byId[Values::int($input, $date, $dutyId, $i)] ?? null;
                        $person = $person?->canHold($duty) ? $person : null;
                        $choices[$date][$dutyId][] = $person;
                        if (null !== $person) {
                            $toWrite[$date][$dutyId][] = $person;
                        }
                    }
                }
            }
            try {
                $result = $synchronizer->fill($quarter, $toWrite);
                $this->addFlash($result['written'] > 0 ? 'success' : 'error', new Phrases(
                    $quarter->isLinked() ? t('%n% place(s) filled in the Google Sheet.', ['%n%' => $result['written']]) : t('%n% place(s) filled in the schedule.', ['%n%' => $result['written']]),
                    $result['skipped'] > 0 ? t('%n% left aside: the cell was filled in the meantime, contains other text, or does not exist in the Sheet.', ['%n%' => $result['skipped']]) : null,
                ));

                return $this->redirectToRoute('schedule', ['quarter' => $quarter->getId()]);
            } catch (\Throwable $e) {
                // The choices on screen are kept.
                $error = t('The Google Sheet could not be filled: %error%', ['%error%' => Translatable::of($e)]);
            }
        } else {
            $choices = $proposal->propose($quarter, $today);
        }
        $ids = array_map(static fn ($p) => (int) $p->getId(), $dutyList);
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
            'quarter' => $quarter,
            'duties' => $dutyList,
            'people' => $peopleList,
            'choice' => $choices,
            'dates' => $dates,
            'already' => $alreadyPlaced,
            'total' => $total,
            'lacking' => $lacking,
            'error' => $error,
        ], new Response(status: null === $error ? 200 : 502));
    }
}
