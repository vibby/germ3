<?php

namespace App\Controller;

use App\Entity\Quarter;
use App\Planning\Insight\Balance;
use App\Planning\Insight\PublicSchedule;
use App\Planning\Insight\Responsiveness;
use App\Planning\Insight\ScheduleTable;
use App\Repository\DutyRepository;
use App\Repository\QuarterRepository;
use App\Security\Scope;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Views of the schedule besides the weeks: how the services are shared out, who answers, a version
 * to print, and the read-only page to share. A department coordinator sees their positions only.
 */
final class InsightController extends AbstractController
{
    public function __construct(
        private readonly QuarterRepository $quarters,
        private readonly DutyRepository $duties,
        private readonly Scope $scope,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(['fr' => '/planning/repartition', 'en' => '/en/schedule/balance', 'de' => '/de/dienstplan/verteilung', 'es' => '/es/planificacion/reparto', 'pt' => '/pt/escala/distribuicao'], name: 'schedule_balance', methods: ['GET'])]
    public function balance(Request $request, Balance $balance): Response
    {
        $quarter = $this->quarter($request);
        $duties = $this->scope->duties($this->duties->inOrder());

        return $this->render('schedule/balance.html.twig', [
            'quarter' => $quarter,
            'quarters' => $this->quarters->findBy([], ['id' => 'DESC']),
            'duties' => $duties,
            'balance' => null === $quarter ? null : $balance->of($quarter, $duties),
        ]);
    }

    #[Route(['fr' => '/planning/reponses', 'en' => '/en/schedule/responses', 'de' => '/de/dienstplan/antworten', 'es' => '/es/planificacion/respuestas', 'pt' => '/pt/escala/respostas'], name: 'schedule_responses', methods: ['GET'])]
    public function responses(Responsiveness $responsiveness): Response
    {
        return $this->render('schedule/responses.html.twig', [
            'rows' => $responsiveness->of($this->scope->duties($this->duties->inOrder())),
            'quarters' => Responsiveness::QUARTERS,
            'months' => Responsiveness::MONTHS,
        ]);
    }

    /** One page per month or the whole quarter, landscape A4; the link to share is managed here too. */
    #[Route(['fr' => '/planning/imprimer', 'en' => '/en/schedule/print', 'de' => '/de/dienstplan/drucken', 'es' => '/es/planificacion/imprimir', 'pt' => '/pt/escala/imprimir'], name: 'schedule_print', methods: ['GET', 'POST'])]
    public function print(Request $request, ScheduleTable $table, PublicSchedule $public): Response
    {
        $quarter = $this->quarter($request);
        $newLink = null;
        if ($request->isMethod('POST')) {
            if (!$this->scope->isSuperAdmin()) {
                throw $this->createAccessDeniedException();
            }
            if (!$this->isCsrfTokenValid('public_schedule', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            if ('revoke' === $request->request->get('action')) {
                $public->revoke();
                $this->addFlash('success', 'The shared link no longer works.');
            } else {
                $newLink = $this->generateUrl('schedule_public', ['token' => $public->create()], UrlGeneratorInterface::ABSOLUTE_URL);
            }
        }
        $month = (string) $request->query->get('month', '');
        $months = null === $quarter ? [] : ScheduleTable::months($quarter);
        if (!\in_array($month, $months, true)) {
            $month = '';
        }
        $response = $this->render('schedule/print.html.twig', [
            'quarter' => $quarter,
            'month' => $month,
            'months' => array_map(static fn (string $m) => ['code' => $m, 'label' => self::monthLabel($m, $request->getLocale())], $months),
            'month_label' => '' === $month ? null : self::monthLabel($month, $request->getLocale()),
            'table' => null === $quarter ? null : $table->of($quarter, $this->scope->duties($this->duties->inOrder()), $request->getLocale(), null, '' === $month ? null : $month),
            'super' => $this->scope->isSuperAdmin(),
            'public_exists' => $public->exists(),
            'new_link' => $newLink,
        ]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** The schedule of the coming weeks, first names only, for whoever has the link. */
    #[Route(['fr' => '/planning-partage/{token}', 'en' => '/en/shared-schedule/{token}', 'de' => '/de/geteilter-dienstplan/{token}', 'es' => '/es/planificacion-compartida/{token}', 'pt' => '/pt/escala-partilhada/{token}'], name: 'schedule_public', requirements: ['token' => '[A-Za-z0-9_-]{20,64}'], methods: ['GET'])]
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
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    private function quarter(Request $request): ?Quarter
    {
        return $request->query->has('quarter')
            ? $this->quarters->find($request->query->getInt('quarter'))
            : $this->quarters->findOneBy([], ['id' => 'DESC']);
    }

    /** "janvier 2027", "January 2027". */
    private static function monthLabel(string $month, string $language): string
    {
        $label = (string) (new \IntlDateFormatter($language, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'Europe/Paris', null, 'LLLL y'))->format(new \DateTimeImmutable($month.'-01 12:00'));

        return mb_strtoupper(mb_substr($label, 0, 1)).mb_substr($label, 1);
    }
}
