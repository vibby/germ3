<?php

namespace App\Controller\Admin;

use App\Language\Dates;
use App\Repository\QuarterRepository;
use App\Repository\ScheduleChangeRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Who changed the schedule, when and where: the latest changes first. */
final class HistoryController extends AbstractController
{
    #[Route(['fr' => '/fr/historique', 'en' => '/en/history', 'de' => '/de/verlauf', 'es' => '/es/historial', 'pt' => '/pt/historico'], name: 'history', methods: ['GET'])]
    public function list(Request $request, ScheduleChangeRepository $changes, QuarterRepository $quarters): Response
    {
        $quarter = $quarters->find($request->query->getInt('quarter'));
        $name = mb_substr(trim($request->query->getString('name')), 0, 100);
        $language = $request->getLocale();
        $list = $changes->latest($quarter, $name);
        $days = [];
        foreach ($list as $change) {
            $date = $change->getDate()->format('Y-m-d');
            $days[$date] ??= Dates::day($date, $language);
        }

        return $this->render('history/list.html.twig', [
            'changes' => $list,
            'days' => $days,
            'quarters' => $quarters->findBy([], ['id' => 'DESC']),
            'filter' => ['quarter' => $quarter, 'name' => $name],
        ]);
    }
}
