<?php

namespace App\Controller;

use App\Privacy\ContactDetails;
use App\Entity\SentMessage;
use App\Messaging\Responder;
use App\Messaging\Reply;
use App\Planning\Sync\Synchronizer;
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
final class ReplyController extends AbstractController
{
    private const ATTEMPTS = 30;

    public function __construct(
        private readonly \App\Repository\SentMessageRepository $messages,
        private readonly Responder $repondeur,
        private readonly EntityManagerInterface $em,
        private readonly ContactDetails $coordonnees,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
        private readonly \App\Language\PersonLanguage $langue,
    ) {
    }

    #[Route(['fr' => '/reponse/{jeton}/{reponse}', 'en' => '/en/reply/{jeton}/{reponse}', 'de' => '/de/antwort/{jeton}/{reponse}', 'es' => '/es/respuesta/{jeton}/{reponse}', 'pt' => '/pt/resposta/{jeton}/{reponse}'], name: 'reply', methods: ['GET', 'POST'], requirements: ['jeton' => '[A-Za-z0-9_-]+', 'reponse' => '[a-z-]+'])]
    public function answer(string $jeton, string $reponse, Request $request): Response
    {
        $essais = $this->cache->getItem('reponse_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($essais->isHit() && $essais->get() >= self::ATTEMPTS) {
            return self::protect(new Response('Too many attempts. Try again in ten minutes.', 429));
        }
        $message = $this->messages->parJetonDeReponse($jeton);
        if (null === $message || !\in_array($reponse, $this->repondeur->possible($message), true)) {
            $this->cache->save($essais->set(($essais->isHit() ? (int) $essais->get() : 0) + 1)->expiresAfter(600));

            return self::protect($this->render('reponse/page.html.twig', ['introuvable' => true, 'coordonnees' => $this->coordonnees], new Response('', 404)));
        }

        $personne = $message->getPerson();
        $this->langue->follow($request, $personne);
        $date = Synchronizer::readableDate($message->getDate()->format('Y-m-d'));
        $passe = $this->repondeur->isPast($message, $reponse);
        $resultat = null;
        if ($request->isMethod('POST') && !$passe) {
            $resultat = $this->repondeur->apply($message, $reponse, \App\Entity\Person::CHANNEL_EMAIL);
            $this->em->flush();
        }

        return self::protect($this->render('reponse/page.html.twig', [
            'introuvable' => false,
            'coordonnees' => $this->coordonnees,
            'prenom' => $personne->getFirstName(),
            'question' => $message->getText(),
            'reponse' => Reply::label($reponse),
            'passe' => $passe,
            'date' => $date,
            'resultat' => $resultat,
        ]));
    }

    /** Ni moteur de recherche, ni cache, ni adresse transmise à un autre site. */
    private static function protect(Response $reponse): Response
    {
        $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $reponse->headers->set('Cache-Control', 'no-store, private');
        $reponse->headers->set('Referrer-Policy', 'no-referrer');

        return $reponse;
    }
}
