<?php

namespace App\Controller;

use App\Entity\AvailabilityResponse;
use App\Privacy\ContactDetails;
use App\Planning\Availability\Availabilities;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterPeriod;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Public page where everyone gives their availability, through their personal link.
 * The address's token is the secret: no account, no CSRF token.
 */
final class AvailabilityController extends AbstractController
{
    /** Beyond that, an IP address that tries invalid links is blocked for ten minutes. */
    private const ATTEMPTS = 30;

    public function __construct(
        private readonly Availabilities $availabilities,
        private readonly ContactDetails $coordinates,
        private readonly \App\Whatsapp\Replies $replies,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
        private readonly \App\Language\PersonLanguage $language,
    ) {
    }

    #[Route(['fr' => '/disponibilites/{token}', 'en' => '/en/availability/{token}', 'de' => '/de/verfuegbarkeit/{token}', 'es' => '/es/disponibilidad/{token}', 'pt' => '/pt/disponibilidade/{token}'], name: 'availability', methods: ['GET', 'POST'], requirements: ['token' => '[^/]+'])]
    public function page(string $token, Request $request): Response
    {
        $attempts = $this->cache->getItem('dispo_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($attempts->isHit() && $attempts->get() >= self::ATTEMPTS) {
            return $this->protect(new Response('Too many attempts. Try again in ten minutes.', 429));
        }
        $link = $this->availabilities->find($token);
        if (null === $link) {
            $this->cache->save($attempts->set(($attempts->isHit() ? (int) $attempts->get() : 0) + 1)->expiresAfter(600));

            return $this->protect($this->render('availability/not_found.html.twig', ['contact' => $this->coordinates], new Response('', 404)));
        }

        [$year, $number] = explode('-T', $link->getPeriod());
        $period = new QuarterPeriod((int) $year, (int) $number);
        $person = $link->getPerson();
        $this->language->follow($request, $person);

        if ($request->isMethod('POST')) {
            // A Saturday without a choice stays available.
            $choices = $request->request->all('response');
            $state = fn (string $saturday) => \is_string($choices[$saturday] ?? null) ? $choices[$saturday] : \App\Entity\AvailabilityResponse::AVAILABLE;
            $this->availabilities->answer(
                $person,
                $period,
                array_values(array_filter($period->saturdays(), fn ($s) => !\in_array($state($s), [\App\Entity\AvailabilityResponse::UNAVAILABLE, \App\Entity\AvailabilityResponse::UNCERTAIN], true))),
                array_values(array_filter($period->saturdays(), fn ($s) => \App\Entity\AvailabilityResponse::UNCERTAIN === $state($s))),
            );
            // Already placed on a Saturday that became unavailable: the slot is offered to others.
            $this->replies->withdrawUnavailable($person, $period);

            return $this->protect($this->redirectToRoute('availability', ['token' => $token, 'saved' => 1], Response::HTTP_SEE_OTHER));
        }

        $response = $this->availabilities->response($person, $period);

        return $this->protect($this->render('availability/page.html.twig', [
            'contact' => $this->coordinates,
            'first_name' => $person->getFirstName(),
            'period' => $period,
            'response' => $response,
            'saved' => $request->query->has('saved'),
            'expires_at' => $link->getExpiresAt()->modify('-1 day'),
            'saturdays' => array_map(fn (string $saturday) => [
                'date' => $saturday,
                'label' => ucfirst(Synchronizer::readableDate($saturday, $request->getLocale())),
                'state' => $response?->state($saturday) ?? \App\Entity\AvailabilityResponse::AVAILABLE,
            ], $period->saturdays()),
        ]));
    }

    /** No search engine, no cache, no address passed on to another site. */
    private function protect(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
