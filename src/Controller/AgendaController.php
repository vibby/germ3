<?php

namespace App\Controller;

use App\Agenda\Agenda;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Le flux iCal d'une personne, interrogé par son agenda (Google, iPhone, Outlook). Le jeton est le secret. */
final class AgendaController extends AbstractController
{
    private const ESSAIS = 30;

    #[Route('/agenda/{id}/{jeton}.ics', name: 'agenda', methods: ['GET'], requirements: ['id' => '\d+', 'jeton' => '[A-Za-z0-9_-]{43}'])]
    public function flux(int $id, string $jeton, Request $request, Agenda $agenda, #[Autowire(service: 'cache.app')] CacheItemPoolInterface $cache): Response
    {
        $essais = $cache->getItem('agenda_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($essais->isHit() && $essais->get() >= self::ESSAIS) {
            return new Response('Trop d’essais. Réessayez dans dix minutes.', 429);
        }
        $personne = $agenda->trouver($id, $jeton);
        if (null === $personne) {
            $cache->save($essais->set(($essais->isHit() ? (int) $essais->get() : 0) + 1)->expiresAfter(600));

            return new Response('Ce lien d’agenda ne marche plus : demandes-en un nouveau sur ta page de services.', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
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
