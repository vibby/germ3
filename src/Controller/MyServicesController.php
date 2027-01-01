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
 * Public page, opened by the link the bot sends to whoever writes to it: the
 * person's next services, each with "Je ne peux pas". The address's token is
 * the secret.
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
        private readonly \App\Planning\Swap\Swaps $swaps,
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

            return self::protect($this->render('signup/expired.html.twig', ['contact' => $this->coordinates, 'account' => true], new Response('', 404)));
        }
        $person = $link->getPerson();
        $this->language->follow($request, $person);

        if ($request->isMethod('POST') && $request->request->has('renew_calendar')) {
            $person->renewCalendar();
            $this->em->flush();
            $this->addFlash('success', 'New calendar link created: the old one no longer works. Subscribe your calendar to this new link.');

            return self::protect($this->redirectToRoute('my_services', ['token' => $token, '_fragment' => 'calendar'], Response::HTTP_SEE_OTHER));
        }
        // Exchanges: offered from one of one's services, answered from the colleague's page.
        if ($request->isMethod('POST') && $request->request->has('swap')) {
            $proposal = $this->em->find(\App\Entity\SwapProposal::class, $request->request->getInt('proposal'));
            $given = $this->em->find(\App\Entity\Assignment::class, $request->request->getInt('service'));
            $taken = $this->em->find(\App\Entity\Assignment::class, $request->request->getInt('with'));
            $result = match ($request->request->get('swap')) {
                'offer' => null === $given || null === $taken ? 'This service no longer exists.' : $this->swaps->propose($person, $given, $taken),
                'accept' => null === $proposal ? 'This service no longer exists.' : $this->swaps->accept($person, $proposal),
                'refuse' => null === $proposal ? 'This service no longer exists.' : $this->swaps->refuse($person, $proposal),
                default => null === $proposal ? 'This service no longer exists.' : $this->swaps->cancel($person, $proposal),
            };
            $this->addFlash('success', $result);

            return self::protect($this->redirectToRoute('my_services', ['token' => $token, '_fragment' => 'services'], Response::HTTP_SEE_OTHER));
        }
        if ($request->isMethod('POST')) {
            $slot = $this->em->find(\App\Entity\Assignment::class, $request->request->getInt('service'));
            $result = null === $slot ? 'This service no longer exists.' : $this->space->declareUnavailable($person, $slot);
            $this->addFlash('success', $result);

            return self::protect($this->redirectToRoute('my_services', ['token' => $token, '_fragment' => 'services'], Response::HTTP_SEE_OTHER));
        }

        return self::protect($this->render('my_services/page.html.twig', [
            'contact' => $this->coordinates,
            'first_name' => $person->getFirstName(),
            'calendar' => $this->calendar->links($person),
            'services' => array_map(fn (\App\Entity\Assignment $a) => [
                'slot' => $a,
                'date' => Synchronizer::readableDate($a->getDate()->format('Y-m-d'), $request->getLocale()),
                'offered' => $this->swaps->pendingFor($a),
                'options' => array_map(static fn (\App\Entity\Assignment $o) => ['slot' => $o, 'text' => \App\Planning\Swap\Swaps::service($o, $request->getLocale())], $this->swaps->options($a)),
            ], $this->space->upcomingServices($person)),
            'swaps' => $this->swaps->pending($person),
            'locale' => $request->getLocale(),
            'token' => $token,
            'expires_at' => $link->getExpiresAt(),
        ]));
    }

    /** No search engine, no cache, no address passed on to another site. */
    private static function protect(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
