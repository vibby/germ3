<?php

namespace App\Controller;

use App\Calendar\Calendar;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Le flux iCal d'une personne, interrogé par son agenda (Google, iPhone, Outlook). Le jeton est le secret. */
final class CalendarController extends AbstractController
{
    private const ATTEMPTS = 30;

    #[Route(['fr' => '/agenda/{id}/{jeton}.ics', 'en' => '/en/calendar/{id}/{jeton}.ics', 'de' => '/de/kalender/{id}/{jeton}.ics', 'es' => '/es/calendario/{id}/{jeton}.ics', 'pt' => '/pt/calendario/{id}/{jeton}.ics'], name: 'calendar_feed', methods: ['GET'], requirements: ['id' => '\d+', 'jeton' => '[A-Za-z0-9_-]{43}'])]
    public function feed(int $id, string $jeton, Request $request, Calendar $agenda, #[Autowire(service: 'cache.app')] CacheItemPoolInterface $cache): Response
    {
        $essais = $cache->getItem('agenda_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($essais->isHit() && $essais->get() >= self::ATTEMPTS) {
            return new Response('Too many attempts. Try again in ten minutes.', 429);
        }
        $personne = $agenda->find($id, $jeton);
        if (null === $personne) {
            $cache->save($essais->set(($essais->isHit() ? (int) $essais->get() : 0) + 1)->expiresAfter(600));

            return new Response('This calendar link no longer works: ask for a new one on your services page.', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $reponse = new Response($agenda->ics($personne), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="mes-services.ics"',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ]);
        $reponse->setPrivate();
        $reponse->setMaxAge(900);

        return $reponse;
    }
}
