<?php

namespace App\Controller;

use App\Confidentialite\Coordonnees;
use App\Entity\SentMessage;
use App\Messagerie\Repondeur;
use App\Messagerie\Reponse;
use App\Planning\Synchronisation\Synchroniseur;
use App\Repository\SentMessageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Les boutons d'un e-mail : « Je confirme », « Je ne suis plus disponible »,
 * « Tout est bon », « Je le remplace ». Le jeton de l'adresse est le secret.
 *
 * L'adresse seule ne change rien : les messageries ouvrent parfois les liens
 * pour les vérifier. La page demande de confirmer d'un bouton (POST).
 */
final class ReponseController extends AbstractController
{
    private const ESSAIS = 30;

    public function __construct(
        private readonly \App\Repository\SentMessageRepository $messages,
        private readonly Repondeur $repondeur,
        private readonly EntityManagerInterface $em,
        private readonly Coordonnees $coordonnees,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
        private readonly \App\Langue\LangueDeLaPersonne $langue,
    ) {
    }

    #[Route('/reponse/{jeton}/{reponse}', name: 'reponse', methods: ['GET', 'POST'], requirements: ['jeton' => '[A-Za-z0-9_-]+', 'reponse' => '[a-z-]+'])]
    public function repondre(string $jeton, string $reponse, Request $request): Response
    {
        $essais = $this->cache->getItem('reponse_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($essais->isHit() && $essais->get() >= self::ESSAIS) {
            return self::proteger(new Response('Too many attempts. Try again in ten minutes.', 429));
        }
        $message = $this->messages->parJetonDeReponse($jeton);
        if (null === $message || !\in_array($reponse, $this->repondeur->possibles($message), true)) {
            $this->cache->save($essais->set(($essais->isHit() ? (int) $essais->get() : 0) + 1)->expiresAfter(600));

            return self::proteger($this->render('reponse/page.html.twig', ['introuvable' => true, 'coordonnees' => $this->coordonnees], new Response('', 404)));
        }

        $personne = $message->getPerson();
        $this->langue->suivre($request, $personne);
        $date = Synchroniseur::dateLisible($message->getDate()->format('Y-m-d'));
        $passe = $this->repondeur->estPasse($message, $reponse);
        $resultat = null;
        if ($request->isMethod('POST') && !$passe) {
            $resultat = $this->repondeur->appliquer($message, $reponse, \App\Entity\Person::CHANNEL_EMAIL);
            $this->em->flush();
        }

        return self::proteger($this->render('reponse/page.html.twig', [
            'introuvable' => false,
            'coordonnees' => $this->coordonnees,
            'prenom' => $personne->getFirstName(),
            'question' => $message->getText(),
            'reponse' => Reponse::libelle($reponse),
            'passe' => $passe,
            'date' => $date,
            'resultat' => $resultat,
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
