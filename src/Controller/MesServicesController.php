<?php

namespace App\Controller;

use App\Agenda\Agenda;
use App\Confidentialite\Coordonnees;
use App\Entity\Assignment;
use App\Messagerie\EspacePersonnel;
use App\Planning\Synchronisation\Synchroniseur;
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
final class MesServicesController extends AbstractController
{
    private const ESSAIS = 30;

    public function __construct(
        private readonly EspacePersonnel $espace,
        private readonly Coordonnees $coordonnees,
        private readonly EntityManagerInterface $em,
        private readonly Agenda $agenda,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
        private readonly \App\Langue\LangueDeLaPersonne $langue,
    ) {
    }

    #[Route('/mes-services/{jeton}', name: 'mes_services', methods: ['GET', 'POST'], requirements: ['jeton' => '[A-Za-z0-9_-]+'])]
    public function page(string $jeton, Request $request): Response
    {
        $essais = $this->cache->getItem('inscription_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($essais->isHit() && $essais->get() >= self::ESSAIS) {
            return self::proteger(new Response('Too many attempts. Try again in ten minutes.', 429));
        }
        $lien = $this->espace->trouver($jeton);
        if (null === $lien) {
            $this->cache->save($essais->set(($essais->isHit() ? (int) $essais->get() : 0) + 1)->expiresAfter(600));

            return self::proteger($this->render('inscription/expiree.html.twig', ['coordonnees' => $this->coordonnees, 'compte' => true], new Response('', 404)));
        }
        $personne = $lien->getPerson();
        $this->langue->suivre($request, $personne);

        if ($request->isMethod('POST') && $request->request->has('renouveler_agenda')) {
            $personne->renewCalendar();
            $this->em->flush();
            $this->addFlash('succes', 'New calendar link created: the old one no longer works. Subscribe your calendar to this new link.');

            return self::proteger($this->redirectToRoute('mes_services', ['jeton' => $jeton, '_fragment' => 'agenda'], Response::HTTP_SEE_OTHER));
        }
        if ($request->isMethod('POST')) {
            $place = $this->em->find(\App\Entity\Assignment::class, $request->request->getInt('service'));
            $resultat = null === $place ? 'This service no longer exists.' : $this->espace->seDireIndisponible($personne, $place);
            $this->addFlash('succes', $resultat);

            return self::proteger($this->redirectToRoute('mes_services', ['jeton' => $jeton, '_fragment' => 'services'], Response::HTTP_SEE_OTHER));
        }

        return self::proteger($this->render('mes_services/page.html.twig', [
            'coordonnees' => $this->coordonnees,
            'prenom' => $personne->getFirstName(),
            'agenda' => $this->agenda->liens($personne),
            'services' => array_map(static fn (\App\Entity\Assignment $a) => ['place' => $a, 'date' => Synchroniseur::dateLisible($a->getDate()->format('Y-m-d'), $request->getLocale())], $this->espace->prochainsServices($personne)),
            'jeton' => $jeton,
            'expire_le' => $lien->getExpiresAt(),
        ]));
    }

    /** Ni moteur de recherche, ni cache, ni adresse transmise à un autre site. */
    private static function proteger(Response $reponse): Response
    {
        $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $reponse->headers->set('Cache-Control', 'no-store, private');
        $reponse->headers->set('Referrer-Policy', 'no-referrer');

        return $reponse;
    }
}
