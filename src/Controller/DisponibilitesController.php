<?php

namespace App\Controller;

use App\Entity\AvailabilityResponse;
use App\Confidentialite\Coordonnees;
use App\Planning\Disponibilites\Disponibilites;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\PeriodeTrimestre;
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
final class DisponibilitesController extends AbstractController
{
    /** Au-delà, une adresse IP qui essaie des liens invalides est bloquée dix minutes. */
    private const ESSAIS = 30;

    public function __construct(
        private readonly Disponibilites $disponibilites,
        private readonly Coordonnees $coordonnees,
        private readonly \App\Whatsapp\Reponses $reponses,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
        private readonly \App\Langue\LangueDeLaPersonne $langue,
    ) {
    }

    #[Route('/disponibilites/{jeton}', name: 'disponibilites', methods: ['GET', 'POST'], requirements: ['jeton' => '[^/]+'])]
    public function page(string $jeton, Request $request): Response
    {
        $essais = $this->cache->getItem('dispo_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($essais->isHit() && $essais->get() >= self::ESSAIS) {
            return $this->proteger(new Response('Too many attempts. Try again in ten minutes.', 429));
        }
        $lien = $this->disponibilites->trouver($jeton);
        if (null === $lien) {
            $this->cache->save($essais->set(($essais->isHit() ? (int) $essais->get() : 0) + 1)->expiresAfter(600));

            return $this->proteger($this->render('disponibilites/introuvable.html.twig', ['coordonnees' => $this->coordonnees], new Response('', 404)));
        }

        [$annee, $numero] = explode('-T', $lien->getPeriod());
        $periode = new PeriodeTrimestre((int) $annee, (int) $numero);
        $personne = $lien->getPerson();
        $this->langue->suivre($request, $personne);

        if ($request->isMethod('POST')) {
            // Un samedi sans choix reste disponible.
            $choix = $request->request->all('reponse');
            $etat = fn (string $samedi) => \is_string($choix[$samedi] ?? null) ? $choix[$samedi] : \App\Entity\AvailabilityResponse::AVAILABLE;
            $this->disponibilites->repondre(
                $personne,
                $periode,
                array_values(array_filter($periode->samedis(), fn ($s) => !\in_array($etat($s), [\App\Entity\AvailabilityResponse::UNAVAILABLE, \App\Entity\AvailabilityResponse::UNCERTAIN], true))),
                array_values(array_filter($periode->samedis(), fn ($s) => \App\Entity\AvailabilityResponse::UNCERTAIN === $etat($s))),
            );
            // Déjà placée un samedi devenu indisponible : la place est proposée à d'autres.
            $this->reponses->desisterLesIndisponibles($personne, $periode);

            return $this->proteger($this->redirectToRoute('disponibilites', ['jeton' => $jeton, 'enregistre' => 1], Response::HTTP_SEE_OTHER));
        }

        $reponse = $this->disponibilites->reponse($personne, $periode);

        return $this->proteger($this->render('disponibilites/page.html.twig', [
            'coordonnees' => $this->coordonnees,
            'prenom' => $personne->getFirstName(),
            'periode' => $periode,
            'reponse' => $reponse,
            'enregistre' => $request->query->has('enregistre'),
            'expire_le' => $lien->getExpiresAt()->modify('-1 day'),
            'samedis' => array_map(fn (string $samedi) => [
                'date' => $samedi,
                'libelle' => ucfirst(Synchroniseur::dateLisible($samedi, $request->getLocale())),
                'etat' => $reponse?->state($samedi) ?? \App\Entity\AvailabilityResponse::AVAILABLE,
            ], $periode->samedis()),
        ]));
    }

    /** Ni moteur de recherche, ni cache, ni adresse transmise à un autre site. */
    private function proteger(Response $reponse): Response
    {
        $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $reponse->headers->set('Cache-Control', 'no-store, private');
        $reponse->headers->set('Referrer-Policy', 'no-referrer');

        return $reponse;
    }
}
