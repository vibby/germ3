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
        private readonly Responder $responder,
        private readonly EntityManagerInterface $em,
        private readonly ContactDetails $coordinates,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
        private readonly \App\Language\PersonLanguage $language,
    ) {
    }

    #[Route(['fr' => '/reponse/{token}/{response}', 'en' => '/en/reply/{token}/{response}', 'de' => '/de/antwort/{token}/{response}', 'es' => '/es/respuesta/{token}/{response}', 'pt' => '/pt/resposta/{token}/{response}'], name: 'reply', methods: ['GET', 'POST'], requirements: ['token' => '[A-Za-z0-9_-]+', 'response' => '[a-z-]+'])]
    public function answer(string $token, string $response, Request $request): Response
    {
        $attempts = $this->cache->getItem('reponse_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($attempts->isHit() && $attempts->get() >= self::ATTEMPTS) {
            return self::protect(new Response('Too many attempts. Try again in ten minutes.', 429));
        }
        $message = $this->messages->byReplyToken($token);
        if (null === $message || !\in_array($response, $this->responder->possible($message), true)) {
            $this->cache->save($attempts->set(($attempts->isHit() ? (int) $attempts->get() : 0) + 1)->expiresAfter(600));

            return self::protect($this->render('reply/page.html.twig', ['introuvable' => true, 'coordonnees' => $this->coordinates], new Response('', 404)));
        }

        $person = $message->getPerson();
        $this->language->follow($request, $person);
        $date = Synchronizer::readableDate($message->getDate()->format('Y-m-d'));
        $past = $this->responder->isPast($message, $response);
        $result = null;
        if ($request->isMethod('POST') && !$past) {
            $result = $this->responder->apply($message, $response, \App\Entity\Person::CHANNEL_EMAIL);
            $this->em->flush();
        }

        return self::protect($this->render('reply/page.html.twig', [
            'introuvable' => false,
            'coordonnees' => $this->coordinates,
            'prenom' => $person->getFirstName(),
            'question' => $message->getText(),
            'reponse' => Reply::label($response),
            'passe' => $past,
            'date' => $date,
            'resultat' => $result,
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
