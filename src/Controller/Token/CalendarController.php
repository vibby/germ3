<?php

namespace App\Controller\Token;

use App\Calendar\Calendar;
use App\Support\Values;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** A person's iCal feed, polled by their calendar (Google, iPhone, Outlook). The token is the secret. */
final class CalendarController extends AbstractController
{
    private const ATTEMPTS = 30;

    #[Route(['fr' => '/fr/agenda/{id}/{token}.ics', 'en' => '/en/calendar/{id}/{token}.ics', 'de' => '/de/kalender/{id}/{token}.ics', 'es' => '/es/calendario/{id}/{token}.ics', 'pt' => '/pt/calendario/{id}/{token}.ics'], name: 'calendar_feed', methods: ['GET'], requirements: ['id' => '\d+', 'token' => '[A-Za-z0-9_-]{43}'])]
    public function feed(int $id, string $token, Request $request, Calendar $calendar, #[Autowire(service: 'cache.app')] CacheItemPoolInterface $cache): Response
    {
        $attempts = $cache->getItem('agenda_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($attempts->isHit() && $attempts->get() >= self::ATTEMPTS) {
            return new Response('Too many attempts. Try again in ten minutes.', 429);
        }
        $person = $calendar->find($id, $token);
        if (null === $person) {
            $cache->save($attempts->set(Values::int($attempts->get()) + 1)->expiresAfter(600));

            return new Response('This calendar link no longer works: ask for a new one on your services page.', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $response = new Response($calendar->ics($person), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="mes-services.ics"',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ]);
        $response->setPrivate();
        $response->setMaxAge(900);

        return $response;
    }
}
