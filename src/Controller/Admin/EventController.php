<?php

namespace App\Controller\Admin;

use App\Entity\Assignment;
use App\Entity\Duty;
use App\Entity\Event;
use App\Entity\SyncedCell;
use App\Entity\Venue;
use App\Language\Phrases;
use App\Repository\DutyRepository;
use App\Repository\EventRepository;
use App\Repository\VenueRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/**
 * The weekly events (Saturday morning service, Wednesday evening…), listed on
 * the Positions page. Their day and their section of the Sheet say where their
 * positions' dates and rows are read: changing them rereads those positions at
 * the next sync.
 */
final class EventController extends AbstractController
{
    /** The days of a Sheet week, from its column's Saturday. */
    public const DAYS = ['Saturday', 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

    public function __construct(
        private readonly EventRepository $events,
        private readonly DutyRepository $duties,
        private readonly VenueRepository $venues,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route(['fr' => '/fr/evenements/nouveau', 'en' => '/en/events/new', 'de' => '/de/termine/neu', 'es' => '/es/eventos/nuevo', 'pt' => '/pt/eventos/novo'], name: 'event_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        return $this->form($request, null);
    }

    #[Route(['fr' => '/fr/evenements/{id}', 'en' => '/en/events/{id}', 'de' => '/de/termine/{id}', 'es' => '/es/eventos/{id}', 'pt' => '/pt/eventos/{id}'], name: 'event_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Event $event, Request $request): Response
    {
        return $this->form($request, $event);
    }

    #[Route(['fr' => '/fr/evenements/{id}/supprimer', 'en' => '/en/events/{id}/delete', 'de' => '/de/termine/{id}/loeschen', 'es' => '/es/eventos/{id}/eliminar', 'pt' => '/pt/eventos/{id}/excluir'], name: 'event_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Event $event, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('event_delete', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        // Its positions are moved or deleted first, one by one: each of them says what it deletes.
        if ($this->duties->count(['event' => $event]) > 0) {
            $this->addFlash('error', t('The event “%event%” still has positions: move them to another event or delete them first.', ['%event%' => $event->getLabel()]));

            return $this->redirectToRoute('event_edit', ['id' => $event->getId()]);
        }
        $label = $event->getLabel();
        $this->em->remove($event);
        $this->em->flush();
        $this->addFlash('success', t('The event “%event%” has been deleted.', ['%event%' => $label]));

        return $this->redirect($this->generateUrl('duties').'#events');
    }

    private function form(Request $request, ?Event $event): Response
    {
        $venues = $this->venues->inOrder();
        $existing = $this->events->inOrder();
        $input = [
            'label' => $event?->getLabel() ?? '',
            'venue' => $event?->getVenue()->getId() ?? ($this->venues->byDefault() ?? $venues[0] ?? null)?->getId() ?? 0,
            'day' => $event?->getDayOffset() ?? 0,
            'time' => $event?->getTime() ?? '',
            'section' => $event?->getSection() ?? '',
            'order' => $event?->getRank() ?? ([] === $existing ? 1 : end($existing)->getRank() + 1),
        ];
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('event', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $input = [
                'label' => trim((string) $request->request->get('label')),
                'venue' => (int) $request->request->get('venue'),
                'day' => (int) $request->request->get('day'),
                'time' => trim((string) $request->request->get('time')),
                'section' => trim((string) $request->request->get('section')),
                'order' => (int) $request->request->get('order'),
            ];
            $venue = $this->venues->find($input['venue']);
            $error = null === $venue ? 'Choose the event’s place.' : $this->error($input);
            if (null === $error && null !== $venue) {
                return $this->save($event, $venue, $input);
            }
        }

        return $this->render('events/form.html.twig', [
            'event' => $event,
            'input' => $input,
            'venues' => $venues,
            'days' => self::DAYS,
            'duties' => null === $event ? [] : $this->duties->findBy(['event' => $event], ['rank' => 'ASC']),
            'error' => $error,
        ], new Response(status: null === $error ? 200 : 422));
    }

    /** @param array{label: string, venue: int, day: int, time: string, section: string, order: int} $input */
    private function error(array $input): ?string
    {
        if ('' === $input['label']) {
            return 'Enter the event’s name.';
        }
        if (mb_strlen($input['label']) > 100 || mb_strlen($input['section']) > 100) {
            return 'A label cannot exceed 100 characters.';
        }
        if (!isset(self::DAYS[$input['day']])) {
            return 'Choose the event’s day.';
        }
        if ('' !== $input['time'] && 1 !== preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $input['time'])) {
            return 'Write the time as 19:30, or leave it empty.';
        }
        if ($input['order'] < 0 || $input['order'] > 1000) {
            return 'The order goes from 0 to 1000.';
        }

        return null;
    }

    /** @param array{label: string, venue: int, day: int, time: string, section: string, order: int} $input */
    private function save(?Event $event, Venue $venue, array $input): Response
    {
        $section = '' === $input['section'] ? null : $input['section'];
        // Its positions' dates or rows move: their schedule in germ is reread from the Sheet.
        $reread = null !== $event && ($event->getDayOffset() !== $input['day'] || $event->getSection() !== $section);
        if (null === $event) {
            $event = new Event($input['label'], $venue, $input['day'], $input['time'], $input['order'], $section);
            $this->em->persist($event);
        } else {
            if ($reread) {
                $this->reread($event);
            }
            $event->update($input['label'], $venue, $input['day'], $input['time'], $input['order'], $section);
        }
        $this->em->flush();
        $this->addFlash('success', new Phrases(t('The event “%event%” is saved.', ['%event%' => $event->getLabel()]), $reread ? 'Synchronise the quarter to read its positions in the Google Sheet.' : null));

        return $this->redirect($this->generateUrl('duties').'#events');
    }

    private function reread(Event $event): void
    {
        $duties = $this->duties->findBy(['event' => $event]);
        if ([] === $duties) {
            return;
        }
        $this->em->createQuery('DELETE FROM '.Assignment::class.' a WHERE a.duty IN (:duties)')->execute(['duties' => $duties]);
        // Also the positions of other events that share a row with one of them.
        $group = array_values(array_filter($this->duties->findAll(), function (Duty $other) use ($duties) {
            foreach ($duties as $duty) {
                if ($other->sharesItsRowWith($duty)) {
                    return true;
                }
            }

            return false;
        }));
        $this->em->createQuery('DELETE FROM '.SyncedCell::class.' c WHERE c.duty IN (:duties)')->execute(['duties' => $group]);
    }
}
