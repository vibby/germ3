<?php

namespace App\Controller;

use App\Calendar\Calendar;
use App\Privacy\ContactDetails;
use App\Entity\Assignment;
use App\Messaging\PersonalSpace;
use App\Planning\Sync\Synchronizer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page publique, ouverte par le lien que le bot envoie à qui lui écrit : les
 * prochains services de la personne, chacun avec « Je ne peux pas ». Le jeton
 * de l'adresse est le secret.
 */
final class MyServicesController extends AbstractController
{
    private const ATTEMPTS = 30;

    public function __construct(
        private readonly PersonalSpace $space,
        private readonly ContactDetails $coordinates,
        private readonly EntityManagerInterface $em,
        private readonly Calendar $calendar,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
        private readonly \App\Language\PersonLanguage $language,
    ) {
    }

    #[Route(['fr' => '/mes-services/{token}', 'en' => '/en/my-services/{token}', 'de' => '/de/meine-dienste/{token}', 'es' => '/es/mis-servicios/{token}', 'pt' => '/pt/meus-servicos/{token}'], name: 'my_services', methods: ['GET', 'POST'], requirements: ['token' => '[A-Za-z0-9_-]+'])]
    public function page(string $token, Request $request): Response
    {
        $attempts = $this->cache->getItem('inscription_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($attempts->isHit() && $attempts->get() >= self::ATTEMPTS) {
            return self::protect(new Response('Too many attempts. Try again in ten minutes.', 429));
        }
        $link = $this->space->find($token);
        if (null === $link) {
            $this->cache->save($attempts->set(($attempts->isHit() ? (int) $attempts->get() : 0) + 1)->expiresAfter(600));

            return self::protect($this->render('signup/expired.html.twig', ['coordonnees' => $this->coordinates, 'compte' => true], new Response('', 404)));
        }
        $person = $link->getPerson();
        $this->language->follow($request, $person);

        if ($request->isMethod('POST') && $request->request->has('renouveler_agenda')) {
            $person->renewCalendar();
            $this->em->flush();
            $this->addFlash('success', 'New calendar link created: the old one no longer works. Subscribe your calendar to this new link.');

            return self::protect($this->redirectToRoute('my_services', ['token' => $token, '_fragment' => 'agenda'], Response::HTTP_SEE_OTHER));
        }
        if ($request->isMethod('POST')) {
            $slot = $this->em->find(\App\Entity\Assignment::class, $request->request->getInt('service'));
            $result = null === $slot ? 'This service no longer exists.' : $this->space->declareUnavailable($person, $slot);
            $this->addFlash('success', $result);

            return self::protect($this->redirectToRoute('my_services', ['token' => $token, '_fragment' => 'services'], Response::HTTP_SEE_OTHER));
        }

        return self::protect($this->render('my_services/page.html.twig', [
            'coordonnees' => $this->coordinates,
            'prenom' => $person->getFirstName(),
            'agenda' => $this->calendar->links($person),
            'services' => array_map(static fn (\App\Entity\Assignment $a) => ['place' => $a, 'date' => Synchronizer::readableDate($a->getDate()->format('Y-m-d'), $request->getLocale())], $this->space->upcomingServices($person)),
            'jeton' => $token,
            'expire_le' => $link->getExpiresAt(),
        ]));
    }

    /** Ni moteur de recherche, ni cache, ni adresse transmise à un autre site. */
    private static function protect(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
