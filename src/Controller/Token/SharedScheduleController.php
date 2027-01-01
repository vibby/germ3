<?php

namespace App\Controller\Token;

use App\Controller\PrivatePage;
use App\Planning\Insight\PublicSchedule;
use App\Planning\Insight\ScheduleTable;
use App\Repository\DutyRepository;
use App\Repository\QuarterRepository;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** The read-only schedule shared by a link (created on the print page). */
final class SharedScheduleController extends AbstractController
{
    use PrivatePage;

    public function __construct(
        private readonly QuarterRepository $quarters,
        private readonly DutyRepository $duties,
        private readonly ClockInterface $clock,
    ) {
    }

    /** The schedule of the coming weeks, first names only, for whoever has the link. */
    #[Route(['fr' => '/fr/planning-partage/{token}', 'en' => '/en/shared-schedule/{token}', 'de' => '/de/geteilter-dienstplan/{token}', 'es' => '/es/planificacion-compartida/{token}', 'pt' => '/pt/escala-partilhada/{token}'], name: 'schedule_public', requirements: ['token' => '[A-Za-z0-9_-]{20,64}'], methods: ['GET'])]
    public function shared(string $token, Request $request, PublicSchedule $public, ScheduleTable $table): Response
    {
        if (!$public->opens($token)) {
            $response = $this->render('schedule/shared_expired.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        } else {
            // From the current week (until the Friday after its Saturday).
            $from = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->modify('-6 days')->format('Y-m-d');
            $tables = [];
            foreach ($this->quarters->findAll() as $quarter) {
                $t = $table->of($quarter, $this->duties->inOrder(), $request->getLocale(), $from);
                if ([] !== $t['rows']) {
                    $tables[$t['rows'][0]['saturday']] = ['quarter' => $quarter, 'table' => $t];
                }
            }
            ksort($tables);
            $response = $this->render('schedule/shared.html.twig', ['tables' => array_values($tables), 'token' => $token]);
        }

        return self::protect($response);
    }
}
