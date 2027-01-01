<?php

namespace App\Controller\Api;

use App\Api\Conflict;
use App\Api\InvalidInput;
use App\Api\Output;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Whatsapp\Replacements;
use App\Whatsapp\Replies;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The schedule's assignments: reading, placing a person, replacing them, confirming or withdrawing,
 * asking for a replacement. Writing goes through the same code as germ's pages: the Google Sheet is
 * written with the same safeguards (a cell edited in the Sheet meanwhile is not overwritten: 409).
 */
#[Route('/api/v1')]
final class AssignmentController extends ApiController
{
    public function __construct(
        private readonly \App\Repository\DutyRepository $duties,
        private readonly ClockInterface $clock,
        private readonly Synchronizer $synchronizer,
        private readonly Replies $replies,
        private readonly Replacements $replacements,
        private readonly \App\Repository\ReplacementRequestRepository $requests,
    ) {
    }

    /** The token holder's upcoming services, except those they withdrew from. */
    #[Route('/me/services', name: 'api_my_services', methods: ['GET'])]
    public function myServices(): JsonResponse
    {
        $assignments = $this->em->createQueryBuilder()
            ->select('a', 'p', 'e', 'l')->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')->join('p.event', 'e')->join('e.venue', 'l')
            ->where('a.person = :person')->andWhere('a.date >= :today')->andWhere('a.status != :refused')
            ->setParameter('person', $this->owner())
            ->setParameter('today', new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d')), Types::DATE_IMMUTABLE)
            ->setParameter('refused', Status::Refused)
            ->orderBy('a.date')->addOrderBy('e.rank')->addOrderBy('p.rank')
            ->getQuery()->getResult();

        return self::data(array_map(Output::assignment(...), $assignments));
    }

    /**
     * A quarter's assignments (the latest by default), within the token's
     * scope. Filters: quarter, duty, from, to (YYYY-MM-DD).
     */
    #[Route('/schedule', name: 'api_schedule', methods: ['GET'])]
    public function schedule(Request $request): JsonResponse
    {
        $quarterId = $this->integer($request, 'quarter');
        $quarter = null === $quarterId
            ? $this->em->getRepository(\App\Entity\Quarter::class)->findOneBy([], ['id' => 'DESC'])
            : $this->find(\App\Entity\Quarter::class, $quarterId);
        if (null === $quarter) {
            return self::data(['quarter' => null, 'assignments' => []]);
        }
        $duties = $this->scope->duties($this->duties->inOrder());
        $dutyId = $this->integer($request, 'duty');
        if (null !== $dutyId) {
            $duties = array_values(array_filter($duties, fn (\App\Entity\Duty $p) => $p->getId() === $dutyId));
        }
        $query = $this->em->createQueryBuilder()
            ->select('a', 'p', 'e', 'l', 'pe')->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')->join('p.event', 'e')->join('e.venue', 'l')->leftJoin('a.person', 'pe')
            ->where('a.quarter = :quarter')->andWhere('a.duty IN (:duties)')
            ->setParameter('quarter', $quarter)->setParameter('duties', [] === $duties ? [0] : $duties)
            ->orderBy('a.date')->addOrderBy('e.rank')->addOrderBy('p.rank')->addOrderBy('a.position');
        foreach (['from' => '>=', 'to' => '<='] as $parameter => $comparison) {
            if (null !== $date = $this->queryDate($request, $parameter)) {
                $query->andWhere("a.date $comparison :$parameter")->setParameter($parameter, $date, Types::DATE_IMMUTABLE);
            }
        }

        return self::data([
            'quarter' => Output::quarter($quarter),
            'assignments' => array_map(Output::assignment(...), $query->getQuery()->getResult()),
        ]);
    }

    /**
     * Puts a person on a free slot of a duty, on a date:
     * {"date": "2027-01-09", "duty_id": 3, "person_id": 12}. 201 with the
     * assignment; 409 if no slot is free any more, if the person is already
     * there, or if the cell was edited in the Sheet.
     */
    #[Route('/schedule/assignments', name: 'api_assign', methods: ['POST'])]
    public function assign(Request $request): JsonResponse
    {
        $body = $this->body($request);
        $duty = $this->dutyFromBody($body);
        $person = $this->personFromBody($body, 'person_id');
        $date = $this->bodyDate($body, 'date');
        $saturday = $duty->saturdayOf($date);
        $quarter = null;
        foreach ($this->em->getRepository(\App\Entity\Quarter::class)->findAll() as $t) {
            if (\in_array($saturday, $t->getSaturdays(), true)) {
                $quarter = $t;
            }
        }
        // The day of the duty's event: its Saturday is indeed a Saturday, of a known quarter.
        if (null === $quarter || '6' !== (new \DateTimeImmutable($saturday))->format('N')) {
            throw InvalidInput::field('date', sprintf('The duty “%s” does not take place on %s in a quarter of germ.', $duty->getLabel(), $date));
        }
        if (!$person->canHold($duty)) {
            throw InvalidInput::field('person_id', sprintf('%s does not have the role “%s” at this venue.', $person->getFullName(), $duty->getLabel()));
        }
        $result = $this->synchronizer->fill($quarter, [$date => [(int) $duty->getId() => [$person]]]);
        if (0 === $result['written']) {
            throw new Conflict('Nothing is written: no free slot left, the person is already there, or the cell was edited in the Google Sheet meanwhile.');
        }
        $assignment = $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy(['quarter' => $quarter, 'date' => new \DateTimeImmutable($date), 'duty' => $duty, 'person' => $person], ['id' => 'DESC']);

        return new JsonResponse(['data' => null === $assignment ? null : Output::assignment($assignment)], Response::HTTP_CREATED);
    }

    /**
     * Replaces the person of a slot with another: {"person_id": 12}.
     * The status goes back to "planned", unless {"status": "confirmed"}.
     */
    #[Route('/schedule/assignments/{id}/person', name: 'api_replace', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function replace(int $id, Request $request): JsonResponse
    {
        $slot = $this->slot($id);
        $body = $this->body($request);
        $person = $this->personFromBody($body, 'person_id');
        $status = $this->statusFromBody($body, Status::Planned) ?? Status::Planned;
        if (Status::Refused === $status) {
            throw InvalidInput::field('status', 'A person being placed has not withdrawn: "planned" or "confirmed".');
        }
        if (!$this->synchronizer->replace($slot, $person, $status)) {
            throw new Conflict('The cell was edited in the Google Sheet meanwhile: nothing is written, the Sheet’s edit is kept (an alert reports it in germ).');
        }

        return new JsonResponse(['data' => Output::assignment($slot)]);
    }

    /**
     * Confirms or withdraws the person of a slot: {"status": "confirmed"},
     * "refused" or "planned". Like their own reply: a withdrawal frees the
     * slot, tells the coordinators (alert) and offers the slot to available
     * people through their channel.
     */
    #[Route('/schedule/assignments/{id}/status', name: 'api_status', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function status(int $id, Request $request): JsonResponse
    {
        $slot = $this->slot($id);
        $status = $this->statusFromBody($this->body($request));
        if (null === $status) {
            throw InvalidInput::field('status', 'Give "status": planned, confirmed or refused.');
        }
        if (null === $slot->getPerson()) {
            throw new Conflict('Nobody is placed here: nothing to confirm or withdraw.');
        }
        if (Status::Planned === $status) {
            $slot->setStatus($status);
        } else {
            $this->replies->apply([$slot], $status);
        }
        $this->em->flush();

        return new JsonResponse(['data' => Output::assignment($slot)]);
    }

    /**
     * Offers the slot to available people (WhatsApp, e-mail, Telegram).
     * 202 with the number of people reached; 409 if a request is already
     * under way, if the date has passed or if nobody is available.
     */
    #[Route('/schedule/assignments/{id}/replacement', name: 'api_request_replacement', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function requestReplacement(int $id, Request $request): JsonResponse
    {
        $this->requireWrite($request);
        $slot = $this->slot($id);
        if (null !== $this->requests->pendingFor($slot)) {
            throw new Conflict('A replacement request is already under way for this slot.');
        }
        $reached = $this->replacements->request($slot);
        if (0 === $reached) {
            throw new Conflict('No request sent: the date has passed, or nobody available could be reached.');
        }

        return new JsonResponse(['data' => ['people_reached' => $reached, 'assignment' => Output::assignment($slot)]], Response::HTTP_ACCEPTED);
    }
}
