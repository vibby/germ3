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
 * Page publique où chacun indique ses disponibilités, par son lien personnel.
 * Le jeton de l'adresse est le secret : pas de compte, pas de jeton CSRF.
 */
final class AvailabilityController extends AbstractController
{
    /** Au-delà, une adresse IP qui essaie des liens invalides est bloquée dix minutes. */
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

            return $this->protect($this->render('availability/not_found.html.twig', ['coordonnees' => $this->coordinates], new Response('', 404)));
        }

        [$year, $number] = explode('-T', $link->getPeriod());
        $period = new QuarterPeriod((int) $year, (int) $number);
        $person = $link->getPerson();
        $this->language->follow($request, $person);

        if ($request->isMethod('POST')) {
            // Un samedi sans choix reste disponible.
            $choices = $request->request->all('reponse');
            $state = fn (string $saturday) => \is_string($choices[$saturday] ?? null) ? $choices[$saturday] : \App\Entity\AvailabilityResponse::AVAILABLE;
            $this->availabilities->answer(
                $person,
                $period,
                array_values(array_filter($period->saturdays(), fn ($s) => !\in_array($state($s), [\App\Entity\AvailabilityResponse::UNAVAILABLE, \App\Entity\AvailabilityResponse::UNCERTAIN], true))),
                array_values(array_filter($period->saturdays(), fn ($s) => \App\Entity\AvailabilityResponse::UNCERTAIN === $state($s))),
            );
            // Déjà placée un samedi devenu indisponible : la place est proposée à d'autres.
            $this->replies->withdrawUnavailable($person, $period);

            return $this->protect($this->redirectToRoute('availability', ['token' => $token, 'enregistre' => 1], Response::HTTP_SEE_OTHER));
        }

        $response = $this->availabilities->response($person, $period);

        return $this->protect($this->render('availability/page.html.twig', [
            'coordonnees' => $this->coordinates,
            'prenom' => $person->getFirstName(),
            'periode' => $period,
            'reponse' => $response,
            'enregistre' => $request->query->has('enregistre'),
            'expire_le' => $link->getExpiresAt()->modify('-1 day'),
            'samedis' => array_map(fn (string $saturday) => [
                'date' => $saturday,
                'libelle' => ucfirst(Synchronizer::readableDate($saturday, $request->getLocale())),
                'etat' => $response?->state($saturday) ?? \App\Entity\AvailabilityResponse::AVAILABLE,
            ], $period->saturdays()),
        ]));
    }

    /** Ni moteur de recherche, ni cache, ni adresse transmise à un autre site. */
    private function protect(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
