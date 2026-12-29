<?php

namespace App\Controller;

use App\Confidentialite\Coordonnees;
use App\Entity\MessageWhatsapp;
use App\Messagerie\Reponse;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Repository\AffectationRepository;
use App\Repository\MessageWhatsappRepository;
use App\Whatsapp\Remplacements;
use App\Whatsapp\Reponses;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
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
        private readonly MessageWhatsappRepository $messages,
        private readonly AffectationRepository $affectations,
        private readonly Reponses $reponses,
        private readonly Remplacements $remplacements,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly Coordonnees $coordonnees,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
    ) {
    }

    #[Route('/reponse/{jeton}/{reponse}', name: 'reponse', methods: ['GET', 'POST'], requirements: ['jeton' => '[A-Za-z0-9_-]+', 'reponse' => '[a-z-]+'])]
    public function repondre(string $jeton, string $reponse, Request $request): Response
    {
        $essais = $this->cache->getItem('reponse_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($essais->isHit() && $essais->get() >= self::ESSAIS) {
            return self::proteger(new Response('Trop d’essais. Réessayez dans dix minutes.', 429));
        }
        $message = $this->messages->parJetonDeReponse($jeton);
        if (null === $message || !\in_array($reponse, $this->possibles($message), true)) {
            $this->cache->save($essais->set(($essais->isHit() ? (int) $essais->get() : 0) + 1)->expiresAfter(600));

            return self::proteger($this->render('reponse/page.html.twig', ['introuvable' => true, 'coordonnees' => $this->coordonnees], new Response('', 404)));
        }

        $personne = $message->getPersonne();
        $date = Synchroniseur::dateLisible($message->getDate()->format('Y-m-d'));
        $aujourdhui = new \DateTimeImmutable($this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
        $passe = Reponse::TOUT_EST_BON !== $reponse && $message->getDate() < $aujourdhui;
        $resultat = null;
        if ($request->isMethod('POST') && !$passe) {
            $resultat = $this->appliquer($message, $reponse);
            $this->em->flush();
        }

        return self::proteger($this->render('reponse/page.html.twig', [
            'introuvable' => false,
            'coordonnees' => $this->coordonnees,
            'prenom' => mb_convert_case($personne->getNom(), \MB_CASE_TITLE),
            'question' => $message->getTexte(),
            'reponse' => Reponse::libelle($reponse),
            'passe' => $passe,
            'date' => $date,
            'resultat' => $resultat,
        ]));
    }

    /** @return list<string> les réponses que ce message propose */
    private function possibles(MessageWhatsapp $message): array
    {
        return match (true) {
            null !== $message->getDemande() => [Reponse::REMPLACE],
            MessageWhatsapp::SUJET_SERVICES === $message->getSujet() => [Reponse::TOUT_EST_BON],
            $message->estUnRappel() => [Reponse::CONFIRME, Reponse::PLUS_DISPONIBLE],
            default => [],
        };
    }

    /** @return string le mot de remerciement affiché */
    private function appliquer(MessageWhatsapp $message, string $reponse): string
    {
        if (Reponse::REMPLACE === $reponse) {
            return $this->remplacements->accepter($message);
        }
        if (Reponse::TOUT_EST_BON === $reponse) {
            $places = $this->reponses->confirmerLeTrimestre($message);

            return [] === $places ? 'Merci ! Il n’y avait rien de plus à confirmer.' : sprintf('Merci ! %d service(s) confirmé(s).', \count($places));
        }
        $places = $this->affectations->findBy(['personne' => $message->getPersonne(), 'date' => $message->getDate()]);
        if ([] === $places) {
            return 'Tu n’es plus au planning ce jour-là. Merci quand même !';
        }
        $statut = Reponse::CONFIRME === $reponse ? Statut::Confirme : Statut::Refuse;
        $this->reponses->appliquer($places, $statut);

        return Statut::Confirme === $statut
            ? 'Merci, c’est confirmé !'
            : 'C’est noté : ta place est libérée, et ton responsable est prévenu. Merci d’avoir prévenu.';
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
